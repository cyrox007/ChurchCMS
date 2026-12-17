<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Saints;

use ChurchCMS\Core\Request;
use ChurchCMS\Core\Response;
use ChurchCMS\Core\ThemeRenderer;

final class SaintsPublicController
{
    public function __construct(
        private readonly SaintCatalogService $catalog,
        private readonly ThemeRenderer $theme,
    ) {
    }

    public function index(Request $request): never
    {
        Response::html(
            $this->theme->render(
                'saints.index',
                ['saints' => $this->catalog->index()],
            ),
        );
    }

    public function show(Request $request, string $publicId): never
    {
        $saint = $this->catalog->detail($publicId);
        if ($saint === null) {
            Response::text('404 Not Found', 404);
        }

        Response::html(
            $this->theme->render(
                'saints.show',
                ['saint' => $saint],
            ),
        );
    }
}
