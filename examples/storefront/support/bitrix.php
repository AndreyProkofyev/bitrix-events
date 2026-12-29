<?php

# No strict_types: Bitrix core dispatches event handlers from non-strict code.

#region Application autoload Shop\\
namespace {
    # В приложении этот загрузчик даёт Composer: "Shop\\": "local/classes/".
    spl_autoload_register(static function (string $class): void {
        $file = dirname(__DIR__) . '/local/classes/' . str_replace('\\', '/', substr($class, 5)) . '.php';
        if (str_starts_with($class, 'Shop\\') && is_file($file)) {
            require_once $file;
        }
    });
}
#endregion Application autoload Shop\\

#region Minimal Bitrix EventManager stub
namespace Bitrix\Main {
    if (!class_exists(EventManager::class, false)) {
        final class EventManager
        {
            public int $failOnAdd = 0;
            /** @var 'false'|'throw'|null */
            public ?string $refuseRemoval = null;
            private static ?self $instance = null;

            /**
             * @var array<int, array{
             *     module: string,
             *     event: string,
             *     callback: callable,
             *     sort: int,
             *     compatible: bool
             * }>
             */
            public array $handlers = [];

            private int $nextKey = 0;
            private int $adds = 0;

            public static function getInstance(): self
            {
                return self::$instance ??= new self();
            }

            public static function replaceInstance(self $instance): void
            {
                self::$instance = $instance;
            }

            public function addEventHandler(
                string $fromModuleId,
                string $eventType,
                callable $callback,
                mixed $includeFile = false,
                int $sort = 100,
            ): int {
                return $this->add(module: $fromModuleId, event: $eventType, callback: $callback, sort: $sort, compatible: false);
            }

            public function addEventHandlerCompatible(
                string $fromModuleId,
                string $eventType,
                callable $callback,
                mixed $includeFile = false,
                int $sort = 100,
            ): int {
                return $this->add(module: $fromModuleId, event: $eventType, callback: $callback, sort: $sort, compatible: true);
            }

            # As in Bitrix core: false when the key is not registered for this event.
            public function removeEventHandler(string $fromModuleId, string $eventType, int $iEventHandlerKey): bool
            {
                if ($this->refuseRemoval === 'throw') {
                    throw new \RuntimeException(message: 'Event manager refused the removal');
                }
                $handler = $this->handlers[$iEventHandlerKey] ?? null;
                if ($this->refuseRemoval !== null || $handler === null || strtoupper($handler['module']) !== strtoupper($fromModuleId) || strtoupper($handler['event']) !== strtoupper($eventType)) {
                    return false;
                }
                unset($this->handlers[$iEventHandlerKey]);

                return true;
            }

            # D7 dispatch as EventManager::send(): D7 handlers get the Event, compatible ones its parameters.
            # Results follow core: values loosely equal to null are dropped, EventResult is kept,
            # any other value is wrapped into EventResult::UNDEFINED.
            public function send(Event $event): void
            {
                foreach ($this->matching(module: $event->getModuleId(), event: $event->getEventType()) as $handler) {
                    $args = $handler['compatible'] ? array_values($event->getParameters()) : [$event];
                    $result = call_user_func_array($handler['callback'], $args);
                    if ($result == null) {
                        continue;
                    }
                    $event->addResult($result instanceof EventResult ? $result : new EventResult(type: EventResult::UNDEFINED, parameters: $result));
                }
            }

            # Legacy dispatch as ExecuteModuleEventEx(): every handler receives the raw argument list.
            /**
             * @param array<array-key, mixed> $args
             * @return list<mixed>
             */
            public function executeModuleEventEx(string $module, string $event, array $args): array
            {
                $results = [];
                foreach ($this->matching(module: $module, event: $event) as $handler) {
                    $results[] = call_user_func_array($handler['callback'], $args);
                }

                return $results;
            }

            /**
             * @return list<array{module: string, event: string, callback: callable, sort: int, compatible: bool}>
             */
            private function matching(string $module, string $event): array
            {
                $matching = array_values(array_filter(
                    $this->handlers,
                    static fn (array $h): bool => $h['module'] === $module && $h['event'] === $event,
                ));
                usort($matching, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

                return $matching;
            }

            private function add(string $module, string $event, callable $callback, int $sort, bool $compatible): int
            {
                if (++$this->adds === $this->failOnAdd) {
                    throw new \RuntimeException(message: 'Event manager refused the handler');
                }
                $key = $this->nextKey++;
                $this->handlers[$key] = ['module' => $module, 'event' => $event, 'callback' => $callback, 'sort' => $sort, 'compatible' => $compatible];

                return $key;
            }
        }

        final class Event
        {
            /** @var list<EventResult> */
            private array $results = [];

            /**
             * @param array<array-key, mixed> $parameters
             */
            public function __construct(
                private readonly string $moduleId,
                private readonly string $type,
                private array $parameters = [],
            ) {}

            public function getModuleId(): string
            {
                return $this->moduleId;
            }

            public function getEventType(): string
            {
                return $this->type;
            }

            public function getParameter(string $key): mixed
            {
                return $this->parameters[$key] ?? null;
            }

            /**
             * @return array<array-key, mixed>
             */
            public function getParameters(): array
            {
                return $this->parameters;
            }

            public function addResult(EventResult $result): void
            {
                $this->results[] = $result;
            }

            /**
             * @return list<EventResult>
             */
            public function getResults(): array
            {
                return $this->results;
            }
        }

        final readonly class EventResult
        {
            public const int UNDEFINED = 0;
            public const int SUCCESS = 1;
            public const int ERROR = 2;

            public function __construct(
                private int $type,
                private mixed $parameters = null,
                private mixed $moduleId = null,
                private mixed $handler = null,
            ) {}

            public function getType(): int
            {
                return $this->type;
            }

            public function getParameters(): mixed
            {
                return $this->parameters;
            }
        }
    }
}
#endregion Minimal Bitrix EventManager stub

#region Demo helpers
namespace Shop\Support {
    use Bitrix\Main\Event;
    use Bitrix\Main\EventManager;
    use RuntimeException;

    final class DemoEvents
    {
        public static function reset(): void
        {
            EventManager::replaceInstance(instance: new EventManager());
        }

        /**
         * @param list<mixed> $args
         * @return list<mixed>
         */
        public static function dispatch(string $module, string $event, array $args): array
        {
            return EventManager::getInstance()->executeModuleEventEx(module: $module, event: $event, args: $args);
        }

        /**
         * @param array<array-key, array<string, mixed>> $items
         */
        public static function dispatchMenu(array &$items): void
        {
            $additional = [];
            EventManager::getInstance()->executeModuleEventEx(
                module: 'main',
                event: 'OnAdminContextMenuShow',
                args: [&$items, &$additional],
            );
        }

        public static function send(Event $event): void
        {
            EventManager::getInstance()->send(event: $event);
        }

        public static function expectSame(mixed $expected, mixed $actual, string $label): void
        {
            if ($expected !== $actual) {
                throw new RuntimeException(message: sprintf(
                    'Assertion failed (%s): expected %s, got %s',
                    $label,
                    var_export($expected, true),
                    var_export($actual, true),
                ));
            }
        }
    }
}
#endregion Demo helpers
