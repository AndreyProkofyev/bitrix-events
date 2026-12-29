<?php

declare(strict_types=1);

namespace Shop\Admin;

use Proand\Bitrix\Events\AsEventListener;
use Proand\Bitrix\Events\EventContext;
use Shop\Support\IblockCodes;

final class BannerPreviewMenu
{
    #region Предпросмотр баннера
    # Добавляем кнопку предпросмотра на форме баннера.
    # Пункты меню меняются по ссылке. Подписка нужна только в Admin.
    /**
     * @param array<array-key, array<string, mixed>> $items
     */
    #[AsEventListener(
        module: 'main',
        event: 'OnAdminContextMenuShow',
        contexts: [EventContext::Admin],
    )]
    public static function addPreviewButton(array &$items): void
    {
        if (
            AdminPage::path() !== '/bitrix/admin/iblock_element_edit.php'
            || (int) AdminPage::query(name: 'IBLOCK_ID') !== IblockCodes::id(code: 'banners')
        ) {
            return;
        }

        $items[] = [
            'TEXT' => 'Предпросмотр баннера на витрине',
            'LINK' => '/?banner_preview=1',
        ];
    }
    #endregion Предпросмотр баннера
}
