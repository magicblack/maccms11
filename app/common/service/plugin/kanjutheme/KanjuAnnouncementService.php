<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

/** 运营公告 manifest（§2.9 可选，无 CMS 时空结构）。 */
final class KanjuAnnouncementService
{
    /**
     * @return array<string, mixed>
     */
    public function manifest(): array
    {
        return [
            'object'     => 'aimovie.announcements.manifest',
            'categories' => [],
            'items'      => [],
        ];
    }
}
