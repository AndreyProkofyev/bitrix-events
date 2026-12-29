<?php

declare(strict_types=1);

namespace Shop\Catalog;

use Proand\Bitrix\Events\AsEventListener;
use Proand\Bitrix\Events\EventContext;
use Shop\Support\IblockCodes;

#region Аудит товара
# Фиксируем успешное обновление товара.
# В этом примере изменения выполняют редактор в Admin и импорт в Cli. sort: 200 ставит аудит после подписок того же события со стандартным sort: 100.
#[AsEventListener(
    module: 'iblock',
    event: 'OnAfterIBlockElementUpdate',
    contexts: [EventContext::Admin, EventContext::Cli],
    sort: 200,
)]
final class PriceAuditService
{
    public static int $instancesCreated = 0;

    /** @var list<string> */
    public static array $auditLog = [];

    public function __construct(
        private readonly string $channel,
    ) {
        self::$instancesCreated++;
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    public function __invoke(array $fields): void
    {
        if (($fields['RESULT'] ?? false) !== true) {
            return;
        }

        $code = IblockCodes::code(iblockId: (int) ($fields['IBLOCK_ID'] ?? 0));
        if ($code === null) {
            return;
        }

        self::$auditLog[] = sprintf('[%s] updated element in %s', $this->channel, $code);
    }
}
#endregion Аудит товара
