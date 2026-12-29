<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events;

use InvalidArgumentException;
use Proand\Bitrix\Events\Internal\DefinitionValidator;
use Proand\Bitrix\Events\Internal\LoggerAdapter;
use Proand\Bitrix\Events\Internal\Signature;
use Proand\Bitrix\Events\Internal\SourceScanner;
use Proand\Bitrix\Events\Internal\TraitAliases;
use Proand\Bitrix\Events\Internal\TrustedFile;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;

/**
 * Scans PHP source directories for #[AsEventListener] attributes and compiles an OPcache-friendly manifest.
 *
 * Listener signatures are analysed here, at build time, and stored in each entry, so the
 * registrar does not reflect the signatures of compiled listeners. PHP keeps a class loaded for the whole process:
 * one process sees one snapshot of the sources. Checking changed sources needs a new process.
 *
 * @phpstan-import-type Declaration from SourceScanner
 *
 * @phpstan-type ManifestEntry array{
 *     module: string,
 *     event: string,
 *     class: class-string,
 *     method: string,
 *     static: bool,
 *     sort: int,
 *     compatible: bool,
 *     contexts: list<string>,
 *     references: string,
 *     parameters: list<string>
 * }
 */
final class ManifestCompiler
{
    /** @var array<string, string> Source hashes loaded into this process by the compiler. */
    private static array $snapshots = [];

    private readonly LoggerAdapter $log;

    /**
     * @param LoggerInterface|null $logger Optional PSR-3 logger. Defaults to NullLogger (no output).
     */
    public function __construct(?LoggerInterface $logger = null)
    {
        $this->log = LoggerAdapter::create(logger: $logger);
    }

    /**
     * Scans the given directories and returns deterministically sorted manifest entries.
     * Finds methods declared in classes and in traits used by those classes.
     *
     * @param list<string> $sourceDirs
     * @return list<ManifestEntry>
     */
    public function compile(array $sourceDirs): array
    {
        if ($sourceDirs === []) {
            throw new InvalidArgumentException(message: 'At least one source directory is required.');
        }

        $scanner = new SourceScanner();
        /** @var array<string, Declaration> $declarations */
        $declarations = [];
        $hashes = [];
        foreach ($sourceDirs as $dir) {
            $realDir = realpath($dir);
            if ($realDir === false || !is_dir($realDir)) {
                throw new InvalidArgumentException(message: sprintf('Source directory does not exist: %s', $dir));
            }

            foreach ($this->findPhpFiles(dir: $realDir) as $file) {
                $contents = is_readable($file) ? @file_get_contents($file) : false;
                if ($contents === false) {
                    throw new RuntimeException(message: sprintf('Cannot read source file: %s', $file));
                }
                $hashes[$file] = hash('sha256', $contents);
                if (isset(self::$snapshots[$file]) && self::$snapshots[$file] !== $hashes[$file]) {
                    throw new RuntimeException(message: sprintf(
                        'Source file %s changed after it was loaded in this PHP process. Run the compilation in a new process.',
                        $file,
                    ));
                }

                foreach ($scanner->scan(file: $file, contents: $contents) as $declaration) {
                    $key = strtolower($declaration['name']);
                    $known = $declarations[$key] ?? null;
                    if ($known !== null && $known['file'] !== $file) {
                        throw new InvalidArgumentException(message: sprintf(
                            'Conflicting declarations of %s in %s and %s.',
                            $declaration['name'],
                            min($known['file'], $file),
                            max($known['file'], $file),
                        ));
                    }
                    $declarations[$key] = $declaration;
                }
            }
        }
        ksort($declarations);
        self::$snapshots = $hashes + self::$snapshots;

        $traits = $this->listenerTraits(declarations: $declarations);
        $aliases = new TraitAliases(declarations: $declarations, scanner: $scanner);

        /** @var list<ManifestEntry> $entries */
        $entries = [];
        $usedTraits = [];
        foreach ($declarations as $key => $declaration) {
            $consumed = $this->consumedListenerTraits(name: $key, declarations: $declarations, traits: $traits);
            if ($declaration['kind'] === 'class') {
                foreach ($consumed as $trait) {
                    $usedTraits[$trait] = true;
                }
            }
            if (!$declaration['attributed'] && $consumed === []) {
                if (self::isLoaded(name: $declaration['name'])) {
                    self::assertSource(name: $declaration['name'], file: $declaration['file']);
                }
                continue;
            }
            if ($declaration['kind'] === 'enum' || $declaration['kind'] === 'interface') {
                throw new InvalidArgumentException(message: sprintf(
                    '#[AsEventListener] on %s %s is not supported. Declare listeners in classes or traits used by classes.',
                    $declaration['kind'],
                    $declaration['name'],
                ));
            }

            foreach ($declaration['traits'] as $trait) {
                self::loadTraits(name: strtolower($trait), declarations: $declarations);
            }
            $reflection = self::load(name: $declaration['name'], file: $declaration['file']);
            if ($declaration['kind'] === 'trait') {
                if ($reflection->getAttributes(name: AsEventListener::class, flags: ReflectionAttribute::IS_INSTANCEOF) !== []) {
                    throw new InvalidArgumentException(message: sprintf(
                        '#[AsEventListener] cannot be declared on trait %s itself. Put it on a trait method.',
                        $declaration['name'],
                    ));
                }
                continue;
            }
            array_push($entries, ...$this->inspectClass(class: $reflection, aliases: $aliases));
        }

        foreach ($traits as $trait => $hasListeners) {
            if ($hasListeners && isset($declarations[$trait]) && !isset($usedTraits[$trait])) {
                throw new InvalidArgumentException(message: sprintf(
                    'Trait %s declares #[AsEventListener], but no class in the source directories uses it.',
                    $declarations[$trait]['name'],
                ));
            }
        }

        usort($entries, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']
            ?: strcmp($a['module'], $b['module'])
            ?: strcmp($a['event'], $b['event'])
            ?: strcmp($a['class'], $b['class'])
            ?: strcmp($a['method'], $b['method']));

        return $entries;
    }

    /**
     * Renders manifest entries as a self-contained PHP file suitable for OPcache.
     *
     * @param list<ManifestEntry> $entries
     */
    public function export(array $entries): string
    {
        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            '# Auto-generated by proand/bitrix-events. Do not edit manually.',
            '',
            'return [',
            "    'schema' => " . var_export(DefinitionValidator::SCHEMA, true) . ',',
            "    'listeners' => [",
        ];

        foreach ($entries as $entry) {
            $lines[] = '        [';
            foreach (DefinitionValidator::MANIFEST_FIELDS as $field) {
                $value = $entry[$field];
                $rendered = is_array($value)
                    ? '[' . implode(', ', array_map(static fn (string $item): string => var_export($item, true), $value)) . ']'
                    : var_export($value, true);
                $lines[] = '            ' . var_export($field, true) . ' => ' . $rendered . ',';
            }
            if ($entry['references'] !== '') {
                $lines[] = "            'adapter' => " . Signature::render(layout: $entry['references'], names: $entry['parameters'], indent: '            ') . ',';
            }
            $lines[] = '        ],';
        }

        $lines[] = '    ],';
        $lines[] = '];';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * Compiles listeners from $sourceDirs and writes the manifest atomically to $outputPath.
     *
     * @param list<string> $sourceDirs
     * @return list<ManifestEntry>
     */
    public function compileToFile(array $sourceDirs, string $outputPath): array
    {
        TrustedFile::assertPath(path: $outputPath);
        $entries = $this->compile(sourceDirs: $sourceDirs);
        $code = $this->export(entries: $entries);

        $dir = dirname($outputPath);
        if (!is_dir($dir) && !@mkdir($dir, 0o755, true) && !is_dir($dir)) {
            throw new RuntimeException(message: sprintf('Cannot create output directory: %s', $dir));
        }

        $tmpPath = $outputPath . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        try {
            if (@file_put_contents($tmpPath, $code, LOCK_EX) !== strlen($code) || !@chmod($tmpPath, 0o644)) {
                throw new RuntimeException(message: sprintf('Cannot write temporary manifest file: %s', $tmpPath));
            }
            if (!@rename($tmpPath, $outputPath)) {
                throw new RuntimeException(message: sprintf('Cannot move compiled manifest into place: %s', $outputPath));
            }
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }

        if ($entries === []) {
            $this->log->log(level: LogLevel::WARNING, message: 'Compiled an empty event listeners manifest', context: [
                'output_path' => $outputPath,
                'source_dirs' => array_values($sourceDirs),
            ]);
        }
        $this->log->log(level: LogLevel::INFO, message: 'Compiled event listeners manifest', context: [
            'listeners_count' => count($entries),
            'output_path' => $outputPath,
            'source_dirs' => array_values($sourceDirs),
        ]);

        return $entries;
    }

    /**
     * Compares the manifest file byte for byte with a fresh export of $sourceDirs.
     * Nothing is written.
     *
     * Boundary: classes already loaded in this PHP process are reflected as loaded.
     * A source change after a previous compilation in the same process is rejected.
     * To verify edited sources against a release artifact, call this from a new process,
     * as bin/bitrix-events compile --check does.
     *
     * @param list<string> $sourceDirs
     */
    public function isUpToDate(array $sourceDirs, string $manifestPath): bool
    {
        TrustedFile::assertPath(path: $manifestPath);
        $resolved = realpath($manifestPath);
        if ($resolved !== false && is_file($resolved)) {
            # A symbolic link named *.php may point to a file the registrar refuses.
            TrustedFile::assertPath(path: $resolved);
        }
        $expected = $this->export(entries: $this->compile(sourceDirs: $sourceDirs));

        $current = is_file($manifestPath) ? @file_get_contents($manifestPath) : false;
        if ($current === $expected) {
            return true;
        }

        $this->log->log(level: LogLevel::WARNING, message: 'Event listeners manifest is missing or out of date', context: [
            'manifest_path' => $manifestPath,
            'exists' => is_file($manifestPath),
        ]);

        return false;
    }

    /**
     * Marks every trait that declares listener methods, including traits loaded from outside the sources.
     *
     * @param array<string, Declaration> $declarations
     * @return array<string, bool>
     */
    private function listenerTraits(array $declarations): array
    {
        $traits = [];
        foreach ($declarations as $key => $declaration) {
            if ($declaration['kind'] === 'trait') {
                $traits[$key] = $declaration['attributed'];
            }
        }
        foreach ($declarations as $declaration) {
            foreach ($declaration['traits'] as $trait) {
                $key = strtolower($trait);
                if (array_key_exists($key, $traits)) {
                    continue;
                }
                $traits[$key] = false;
                if (trait_exists($trait)) {
                    $reflection = new ReflectionClass(objectOrClass: $trait);
                    foreach ($reflection->getMethods() as $method) {
                        if ($method->getAttributes(name: AsEventListener::class, flags: ReflectionAttribute::IS_INSTANCEOF) !== []) {
                            $traits[$key] = true;
                            break;
                        }
                    }
                }
            }
        }

        return $traits;
    }

    /**
     * @param array<string, Declaration> $declarations
     * @param array<string, bool> $traits
     * @param array<string, true> $seen
     * @return list<string>
     */
    private function consumedListenerTraits(string $name, array $declarations, array $traits, array $seen = []): array
    {
        $found = [];
        foreach ($declarations[$name]['traits'] ?? [] as $trait) {
            $key = strtolower($trait);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if ($traits[$key] ?? false) {
                $found[] = $key;
            }
            array_push($found, ...$this->consumedListenerTraits(name: $key, declarations: $declarations, traits: $traits, seen: $seen));
        }

        return array_values(array_unique($found));
    }

    /**
     * @param array<string, Declaration> $declarations
     */
    private static function loadTraits(string $name, array $declarations): void
    {
        $declaration = $declarations[$name] ?? null;
        if ($declaration === null || $declaration['kind'] !== 'trait' || trait_exists($declaration['name'], false)) {
            return;
        }
        foreach ($declaration['traits'] as $trait) {
            self::loadTraits(name: strtolower($trait), declarations: $declarations);
        }
        self::load(name: $declaration['name'], file: $declaration['file']);
    }

    /**
     * @return ReflectionClass<object>
     */
    private static function load(string $name, string $file): ReflectionClass
    {
        class_exists($name) || trait_exists($name);
        if (!self::isLoaded(name: $name)) {
            TrustedFile::load(path: $file);
        }
        if (!self::isLoaded(name: $name)) {
            throw new InvalidArgumentException(message: sprintf('Declaration %s was not defined by %s.', $name, $file));
        }
        self::assertSource(name: $name, file: $file);

        return new ReflectionClass(objectOrClass: $name);
    }

    private static function isLoaded(string $name): bool
    {
        return class_exists($name, false) || trait_exists($name, false) || interface_exists($name, false) || enum_exists($name, false);
    }

    private static function assertSource(string $name, string $file): void
    {
        $loaded = (new ReflectionClass(objectOrClass: $name))->getFileName();
        if ($loaded === false || realpath($loaded) !== $file) {
            throw new InvalidArgumentException(message: sprintf(
                '%s is loaded from %s, but the source directory declares it in %s.',
                $name,
                $loaded === false ? 'an internal source' : $loaded,
                $file,
            ));
        }
    }

    /**
     * @return list<string>
     */
    private function findPhpFiles(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            iterator: new RecursiveDirectoryIterator(directory: $dir, flags: RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (strtolower($file->getExtension()) !== 'php' || $file->isDir()) {
                continue;
            }
            $files[] = realpath($file->getPathname()) ?: $file->getPathname();
        }

        sort($files);

        return array_values(array_unique($files));
    }

    /**
     * @param ReflectionClass<object> $class
     * @return list<ManifestEntry>
     */
    private function inspectClass(ReflectionClass $class, TraitAliases $aliases): array
    {
        /** @var list<ManifestEntry> $entries */
        $entries = [];

        $classAttributes = $class->getAttributes(name: AsEventListener::class, flags: ReflectionAttribute::IS_INSTANCEOF);
        if ($classAttributes !== []) {
            if ($class->isAbstract()) {
                throw new InvalidArgumentException(message: sprintf(
                    '#[AsEventListener] cannot be declared on abstract class %s.',
                    $class->getName(),
                ));
            }

            if (!$class->hasMethod(name: '__invoke')) {
                throw new InvalidArgumentException(message: sprintf(
                    'Class %s has #[AsEventListener] on the class level but does not define public __invoke().',
                    $class->getName(),
                ));
            }

            $invoke = $class->getMethod(name: '__invoke');
            if (!$invoke->isPublic()) {
                throw new InvalidArgumentException(message: sprintf(
                    'Class %s::__invoke() must be public to be used with #[AsEventListener].',
                    $class->getName(),
                ));
            }

            foreach ($classAttributes as $attr) {
                $entries[] = $this->buildEntry(class: $class, method: $invoke, listener: $attr->newInstance());
            }
        }

        $aliased = $aliases->of(class: $class);
        foreach ($class->getMethods() as $method) {
            # Trait methods are reported as declared by the consuming class.
            if ($method->getDeclaringClass()->getName() !== $class->getName()) {
                continue;
            }
            # An alias of a trait method is not a separate listener.
            if (isset($aliased[strtolower($method->getName())])) {
                continue;
            }

            $methodAttributes = $method->getAttributes(name: AsEventListener::class, flags: ReflectionAttribute::IS_INSTANCEOF);
            if ($methodAttributes === []) {
                continue;
            }

            if ($class->isAbstract()) {
                throw new InvalidArgumentException(message: sprintf(
                    '#[AsEventListener] cannot be declared on abstract class %s::%s().',
                    $class->getName(),
                    $method->getName(),
                ));
            }

            if (!$method->isPublic()) {
                throw new InvalidArgumentException(message: sprintf(
                    'Event listener %s::%s() must be public.',
                    $class->getName(),
                    $method->getName(),
                ));
            }

            if ($method->isConstructor() || $method->isDestructor()) {
                throw new InvalidArgumentException(message: sprintf(
                    'Event listener %s::%s() cannot be a constructor or destructor.',
                    $class->getName(),
                    $method->getName(),
                ));
            }

            foreach ($methodAttributes as $attr) {
                $entries[] = $this->buildEntry(class: $class, method: $method, listener: $attr->newInstance());
            }
        }

        return $entries;
    }

    /**
     * @param ReflectionClass<object> $class
     * @return ManifestEntry
     */
    private function buildEntry(ReflectionClass $class, ReflectionMethod $method, AsEventListener $listener): array
    {
        $module = trim($listener->module);
        $event = trim($listener->event);

        if ($module === '') {
            throw new InvalidArgumentException(message: sprintf(
                '#[AsEventListener] on %s::%s() requires a non-empty module name.',
                $class->getName(),
                $method->getName(),
            ));
        }

        if ($event === '') {
            throw new InvalidArgumentException(message: sprintf(
                '#[AsEventListener] on %s::%s() requires a non-empty event name.',
                $class->getName(),
                $method->getName(),
            ));
        }

        if ($listener->contexts === [] || !array_is_list($listener->contexts)) {
            throw new InvalidArgumentException(message: sprintf(
                '#[AsEventListener] on %s::%s() requires a non-empty list of EventContext values.',
                $class->getName(),
                $method->getName(),
            ));
        }

        $contexts = [];
        foreach ($listener->contexts as $context) {
            if (!$context instanceof EventContext) {
                throw new InvalidArgumentException(message: sprintf(
                    '#[AsEventListener] on %s::%s() expects EventContext instances in $contexts.',
                    $class->getName(),
                    $method->getName(),
                ));
            }
            $contexts[$context->value] = $context->value;
        }

        $references = Signature::of(function: $method);
        $parameters = $references === '' ? [] : Signature::names(function: $method);
        try {
            Signature::assertNames(layout: $references, names: $parameters);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException(
                message: sprintf('%s::%s(): %s', $class->getName(), $method->getName(), $error->getMessage()),
                previous: $error,
            );
        }

        return [
            'module' => $module,
            'event' => $event,
            'class' => $class->getName(),
            'method' => $method->getName(),
            'static' => $method->isStatic(),
            'sort' => $listener->sort,
            'compatible' => $listener->compatible,
            'contexts' => array_values($contexts),
            'references' => $references,
            'parameters' => $parameters,
        ];
    }
}
