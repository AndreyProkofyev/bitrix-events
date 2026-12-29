<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events;

use Attribute;

/**
 * Declares a Bitrix event handler on a public method or an invokable class (__invoke).
 *
 * ManifestCompiler collects these attributes and analyses listener signatures at build time.
 * EventRegistrar does not search for attributes or analyse compiled signatures at runtime;
 * it only loads the classes of active listeners through the application autoloader.
 */
#[Attribute(flags: Attribute::TARGET_METHOD | Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class AsEventListener
{
    /**
     * @param non-empty-string $module Bitrix module ID (for example: 'main', 'iblock', 'sale').
     * @param non-empty-string $event Bitrix event name (for example: 'OnAdminContextMenuShow').
     * @param list<EventContext> $contexts Non-empty list of contexts where the listener is subscribed.
     * @param int $sort Bitrix event sort order (lower runs earlier on the same event, default 100).
     * @param bool $compatible True for addEventHandlerCompatible(), false for D7 addEventHandler().
     */
    public function __construct(
        public string $module,
        public string $event,
        public array $contexts = [EventContext::Public, EventContext::Admin, EventContext::Cli],
        public int $sort = 100,
        public bool $compatible = true,
    ) {}
}
