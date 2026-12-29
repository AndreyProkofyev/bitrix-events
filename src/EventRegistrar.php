<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events;

use Bitrix\Main\EventManager;
use Closure;
use InvalidArgumentException;
use Proand\Bitrix\Events\Internal\DefinitionValidator;
use Proand\Bitrix\Events\Internal\Invocation;
use Proand\Bitrix\Events\Internal\LoggerAdapter;
use Proand\Bitrix\Events\Internal\Signature;
use Proand\Bitrix\Events\Internal\TrustedFile;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ReflectionFunction;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Registers compiled event listeners and optional extra definitions into Bitrix EventManager.
 *
 * The registrar reads the compiled manifest, validates every definition, filters them by the
 * current EventContext and subscribes the matching ones. It never scans the filesystem or
 * searches for #[AsEventListener] attributes. Compiled listeners carry their parameter layout,
 * so runtime only autoloads the classes of active listeners. Reflection is limited to active
 * extraDefinitions: class+method targets and callbacks wrapped for logging or onError,
 * and to the static check of a compiled listener whose class declares __callStatic().
 * Non-static services are created lazily on the first event and reused by this instance.
 *
 * @phpstan-import-type Definition from DefinitionValidator
 *
 * @phpstan-type ExtraEventDefinition array{
 *     module: string,
 *     event: string,
 *     callback?: callable,
 *     class?: class-string,
 *     method?: string,
 *     static?: bool,
 *     sort?: int,
 *     compatible?: bool,
 *     contexts?: non-empty-list<string|EventContext>
 * }
 */
final class EventRegistrar
{
    /**
     * Event managers left with unconfirmed removals. Bitrix keeps one manager per process,
     * so the block applies to every registrar of that process.
     *
     * @var WeakMap<EventManager, int>|null
     */
    private static ?WeakMap $blockedManagers = null;

    private bool $registered = false;
    private int $registeredCount = 0;

    /** @var array<class-string, object> */
    private array $resolvedServices = [];

    private readonly LoggerAdapter $log;

    /**
     * @param string $manifestPath Path to compiled PHP manifest (or empty string to register only $extraDefinitions).
     * @param list<ExtraEventDefinition> $extraDefinitions Additional definitions, e.g. IblockCacheInvalidator::eventDefinitions().
     * @param (Closure(class-string): object)|null $serviceResolver Factory / PSR-11 adapter for non-static listeners.
     * @param (Closure(): EventContext)|null $contextDetector Custom context detector (useful for tests, REST, or 1C exchange).
     * @param (Closure(Throwable, string, string): void)|null $onError Optional error handler receiving ($exception, $module, $event).
     * @param LoggerInterface|null $logger Optional PSR-3 logger. Defaults to NullLogger (no output). Event arguments are never logged.
     */
    public function __construct(
        private readonly string $manifestPath,
        private readonly array $extraDefinitions = [],
        private readonly ?Closure $serviceResolver = null,
        private readonly ?Closure $contextDetector = null,
        private readonly ?Closure $onError = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->log = LoggerAdapter::create(logger: $logger);
    }

    /**
     * Creates a registrar and subscribes its listeners immediately.
     *
     * @param list<ExtraEventDefinition> $extraDefinitions
     * @param (Closure(class-string): object)|null $serviceResolver
     * @param (Closure(): EventContext)|null $contextDetector
     * @param (Closure(Throwable, string, string): void)|null $onError
     * @param LoggerInterface|null $logger Optional PSR-3 logger. Defaults to NullLogger (no output).
     */
    public static function boot(
        string $manifestPath,
        array $extraDefinitions = [],
        ?Closure $serviceResolver = null,
        ?Closure $contextDetector = null,
        ?Closure $onError = null,
        ?LoggerInterface $logger = null,
    ): self {
        $registrar = new self(
            manifestPath: $manifestPath,
            extraDefinitions: $extraDefinitions,
            serviceResolver: $serviceResolver,
            contextDetector: $contextDetector,
            onError: $onError,
            logger: $logger,
        );
        $registrar->register();

        return $registrar;
    }

    public function detectContext(): EventContext
    {
        if ($this->contextDetector !== null) {
            return ($this->contextDetector)();
        }

        if (PHP_SAPI === 'cli') {
            return EventContext::Cli;
        }

        if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
            return EventContext::Admin;
        }

        return EventContext::Public;
    }

    /**
     * Prepares every subscription, then registers them into Bitrix EventManager.
     * On a manager failure the handlers added by this call are removed again.
     * If a removal is not confirmed, no registrar of this process subscribes to that manager again.
     * Idempotent per registrar instance after success.
     *
     * @return int Number of event handlers registered in the current context.
     */
    public function register(): int
    {
        if ($this->registered) {
            return $this->registeredCount;
        }
        self::assertNotBlocked(events: EventManager::getInstance());

        $definitions = [
            ...$this->loadManifest(),
            ...DefinitionValidator::extras(extraDefinitions: $this->extraDefinitions),
        ];
        $currentContext = $this->detectContext();

        $plan = [];
        $skipped = 0;
        foreach ($definitions as $definition) {
            if (!in_array($currentContext->value, $definition['contexts'], true)) {
                $skipped++;
                continue;
            }
            try {
                $plan[] = [$definition, $this->buildCallback(definition: $definition)];
            } catch (InvalidArgumentException $error) {
                if ($definition['source'] !== 'manifest') {
                    throw $error;
                }
                throw new InvalidArgumentException(message: $error->getMessage() . ' ' . $this->rebuildHint(), previous: $error);
            }
        }

        $events = EventManager::getInstance();
        self::assertNotBlocked(events: $events);
        $added = [];
        try {
            foreach ($plan as [$definition, $callback]) {
                $key = $definition['compatible']
                    ? $events->addEventHandlerCompatible(fromModuleId: $definition['module'], eventType: $definition['event'], callback: $callback, includeFile: false, sort: $definition['sort'])
                    : $events->addEventHandler(fromModuleId: $definition['module'], eventType: $definition['event'], callback: $callback, includeFile: false, sort: $definition['sort']);
                $added[] = [$definition['module'], $definition['event'], $key];
            }
        } catch (Throwable $error) {
            $this->rollback(events: $events, added: $added);
            throw $error;
        }

        $this->registered = true;
        $this->registeredCount = count($plan);

        $this->log->log(level: LogLevel::DEBUG, message: 'Registered event listeners', context: [
            'context' => $currentContext->value,
            'registered' => $this->registeredCount,
            'skipped' => $skipped,
        ]);

        return $this->registeredCount;
    }

    public function isRegistered(): bool
    {
        return $this->registered;
    }

    public function registeredCount(): int
    {
        return $this->registeredCount;
    }

    private static function assertNotBlocked(EventManager $events): void
    {
        $unconfirmed = self::$blockedManagers[$events] ?? 0;
        if ($unconfirmed > 0) {
            throw new RuntimeException(message: sprintf(
                'Registration is blocked: removal of %d event handler(s) after a failed registration was not confirmed. Retrying could subscribe them twice.',
                $unconfirmed,
            ));
        }
    }

    /**
     * @param list<array{0: string, 1: string, 2: mixed}> $added
     */
    private function rollback(EventManager $events, array $added): void
    {
        $failed = 0;
        foreach (array_reverse($added) as [$module, $event, $key]) {
            try {
                if ($events->removeEventHandler(fromModuleId: $module, eventType: $event, iEventHandlerKey: $key) !== true) {
                    $failed++;
                }
            } catch (Throwable) {
                $failed++;
            }
        }
        if ($failed > 0) {
            self::$blockedManagers ??= new WeakMap();
            self::$blockedManagers[$events] = $failed;
        }

        $this->log->log(
            level: LogLevel::WARNING,
            message: $failed === 0
                ? 'Rolled back event listeners after a registration failure'
                : 'Rollback of event listeners was not confirmed; further registration is blocked',
            context: [
                'removed' => count($added) - $failed,
                'failed' => $failed,
            ],
        );
    }

    /**
     * @return list<Definition>
     */
    private function loadManifest(): array
    {
        if ($this->manifestPath === '') {
            return [];
        }

        if (!is_file($this->manifestPath)) {
            throw new RuntimeException(message: sprintf(
                'Compiled events manifest not found at %s. %s',
                $this->manifestPath,
                $this->rebuildHint(),
            ));
        }

        try {
            $file = TrustedFile::resolve(path: $this->manifestPath);
        } catch (RuntimeException $error) {
            throw new RuntimeException(message: $error->getMessage() . ' ' . $this->rebuildHint(), previous: $error);
        }
        $data = TrustedFile::load(path: $file);
        if (!is_array($data)) {
            throw new RuntimeException(message: sprintf(
                'Events manifest %s must return an array. %s',
                $this->manifestPath,
                $this->rebuildHint(),
            ));
        }

        try {
            return DefinitionValidator::manifest(data: $data);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException(message: $error->getMessage() . ' ' . $this->rebuildHint(), previous: $error);
        }
    }

    private function rebuildHint(): string
    {
        $path = TrustedFile::isSupportedPath(path: $this->manifestPath) ? $this->manifestPath : 'local/var/cache/events.php';
        $output = preg_match('/\\A[\\w.\/-]+\\z/', $path) === 1 ? $path : escapeshellarg($path);

        return sprintf(
            'Run: vendor/bin/bitrix-events compile --src=local/classes --out=%s (replace local/classes with your listener directory)',
            $output,
        );
    }

    /**
     * @param Definition $definition
     */
    private function buildCallback(array $definition): callable
    {
        $wrap = $this->onError !== null || $this->log->enabled;
        $class = $definition['class'];
        $method = $definition['method'];

        if ($class === null || $method === null) {
            $callback = $definition['callback'];
            if (!is_callable($callback)) {
                throw self::invalid(definition: $definition, field: 'callback', problem: 'must be callable');
            }
            if (!$wrap) {
                return $callback;
            }
            [$owner, $name] = self::describeCallback(callback: $callback);
            $function = new ReflectionFunction(function: Closure::fromCallable(callback: $callback));

            return Signature::adapt(
                invocation: new Invocation(
                    target: static fn (): callable => $callback,
                    onFailure: $this->failureHandler(definition: $definition, class: $owner, method: $name),
                    names: Signature::names(function: $function),
                ),
                layout: self::layoutOf(definition: $definition, field: 'callback', function: $function),
            );
        }

        if (!class_exists($class)) {
            throw self::invalid(definition: $definition, field: 'class', problem: 'class is not available through the autoloader');
        }
        if (!method_exists($class, $method)) {
            throw self::invalid(definition: $definition, field: 'method', problem: 'method does not exist');
        }

        $layout = $definition['references'];
        $isStatic = $definition['static'];
        $names = [];
        if ($layout === null) {
            $reflection = new ReflectionMethod(objectOrMethod: $class, method: $method);
            if (!$reflection->isPublic() || $reflection->isConstructor() || $reflection->isDestructor() || $reflection->getDeclaringClass()->isAbstract()) {
                throw self::invalid(definition: $definition, field: 'method', problem: 'must be a public listener method of a concrete class');
            }
            if ($isStatic !== null && $isStatic !== $reflection->isStatic()) {
                throw self::invalid(definition: $definition, field: 'static', problem: 'does not match the method declaration');
            }
            $isStatic = $reflection->isStatic();
            if (!$isStatic || $wrap) {
                $layout = self::layoutOf(definition: $definition, field: 'method', function: $reflection);
                $names = Signature::names(function: $reflection);
            }
        } elseif ($isStatic !== true) {
            self::assertInstanceMethod(definition: $definition, class: $class, method: $method);
        } else {
            self::assertStaticMethod(definition: $definition, class: $class, method: $method);
        }

        if ($isStatic === true) {
            $callback = [$class, $method];
            if (!is_callable($callback)) {
                throw self::invalid(definition: $definition, field: 'method', problem: 'is not a public static method');
            }
            if (!$wrap) {
                return $callback;
            }
            $target = static fn (): callable => $callback;
        } else {
            # Non-static listener: the service is resolved on the first event and then reused.
            $target = function () use ($class, $method): callable {
                $callback = [$this->resolveService(class: $class), $method];
                if (!is_callable($callback)) {
                    throw new RuntimeException(message: sprintf('%s::%s() is not callable on the resolved service.', $class, $method));
                }

                return $callback;
            };
        }

        $invocation = new Invocation(
            target: $target,
            onFailure: $wrap ? $this->failureHandler(definition: $definition, class: $class, method: $method) : null,
            names: $names,
        );
        if ($definition['adapter'] !== null) {
            $adapter = ($definition['adapter'])($invocation);
            if (!$adapter instanceof Closure) {
                throw self::invalid(definition: $definition, field: 'adapter', problem: 'must return a Closure');
            }

            return $adapter;
        }

        return Signature::adapt(invocation: $invocation, layout: (string) $layout);
    }

    /**
     * Checks a compiled non-static listener without reflecting its signature.
     *
     * @param Definition $definition
     * @param class-string $class
     */
    private static function assertInstanceMethod(array $definition, string $class, string $method): void
    {
        $name = strtolower($method);
        if ($name === '__construct' || $name === '__destruct' || !in_array($name, array_map(strtolower(...), get_class_methods($class)), true)) {
            throw self::invalid(definition: $definition, field: 'method', problem: 'must be a public listener method');
        }
        if (is_callable([$class, $method])) {
            throw self::invalid(definition: $definition, field: 'static', problem: 'does not match the method declaration');
        }
    }

    /**
     * Checks a compiled static listener. is_callable() alone also accepts a non-public
     * or non-static method of a class with __callStatic().
     *
     * @param Definition $definition
     * @param class-string $class
     */
    private static function assertStaticMethod(array $definition, string $class, string $method): void
    {
        $name = strtolower($method);
        $methods = array_map(strtolower(...), get_class_methods($class));
        if ($name === '__construct' || $name === '__destruct' || !in_array($name, $methods, true)) {
            throw self::invalid(definition: $definition, field: 'method', problem: 'is not a public static method');
        }
        if (in_array('__callstatic', $methods, true) && !(new ReflectionMethod(objectOrMethod: $class, method: $method))->isStatic()) {
            throw self::invalid(definition: $definition, field: 'static', problem: 'does not match the method declaration');
        }
    }

    /**
     * Logs only technical metadata; the original exception goes to onError or is rethrown.
     *
     * @param Definition $definition
     * @return Closure(Throwable): null
     */
    private function failureHandler(array $definition, ?string $class, ?string $method): Closure
    {
        $module = $definition['module'];
        $event = $definition['event'];

        return function (Throwable $error) use ($module, $event, $class, $method): null {
            $code = $error->getCode();
            $this->log->log(level: LogLevel::ERROR, message: 'Event listener failed', context: [
                'module' => $module,
                'event' => $event,
                'class' => $class,
                'method' => $method,
                'exception_class' => $error::class,
                'exception_code' => is_int($code) ? $code : null,
            ]);

            if ($this->onError === null) {
                throw $error;
            }

            ($this->onError)($error, $module, $event);

            return null;
        };
    }

    /**
     * @param Definition $definition
     */
    private static function layoutOf(array $definition, string $field, \ReflectionFunctionAbstract $function): string
    {
        try {
            return Signature::checkedPrebuilt(layout: Signature::of(function: $function));
        } catch (InvalidArgumentException) {
            throw self::invalid(definition: $definition, field: $field, problem: 'unsupported by-reference parameter layout');
        }
    }

    /**
     * @param Definition $definition
     */
    private static function invalid(array $definition, string $field, string $problem): InvalidArgumentException
    {
        return DefinitionValidator::error(source: $definition['source'], index: $definition['index'], field: $field, problem: $problem);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private static function describeCallback(callable $callback): array
    {
        if (is_array($callback)) {
            $class = is_object($callback[0]) ? $callback[0]::class : (string) $callback[0];

            return [$class, (string) $callback[1]];
        }

        if ($callback instanceof Closure) {
            $reflection = new ReflectionFunction(function: $callback);
            $name = $reflection->getName();

            return [$reflection->getClosureScopeClass()?->getName(), str_contains($name, '{closure') ? null : $name];
        }

        if (is_object($callback)) {
            return [$callback::class, '__invoke'];
        }

        if (str_contains($callback, '::')) {
            [$class, $method] = explode('::', $callback, 2);

            return [$class, $method];
        }

        return [null, $callback];
    }

    /**
     * @param class-string $class
     */
    private function resolveService(string $class): object
    {
        if (isset($this->resolvedServices[$class])) {
            return $this->resolvedServices[$class];
        }

        /** @var mixed $service */
        $service = $this->serviceResolver !== null
            ? ($this->serviceResolver)($class)
            : new $class();
        if (!is_object($service)) {
            throw new RuntimeException(message: sprintf('serviceResolver must return an object for %s.', $class));
        }

        return $this->resolvedServices[$class] = $service;
    }
}
