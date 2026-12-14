<?php

declare(strict_types=1);

namespace ChurchCMS\Modules\Ministries;

use ChurchCMS\Core\Request;
use ChurchCMS\Core\Response;
use ChurchCMS\Core\ThemeRenderer;

final class MinistriesPublicController
{
    public function __construct(
        private readonly MinistryCatalogService $catalog,
        private readonly ThemeRenderer $theme,
    ) {
    }

    public function index(Request $request): never
    {
        Response::html(
            $this->theme->render(
                'ministries.index',
                ['ministries' => $this->catalog->index()],
            ),
        );
    }

    public function show(Request $request, string $publicId): never
    {
        $ministry = $this->catalog->detail($publicId);
        if ($ministry === null) {
            Response::text('404 Not Found', 404);
        }

        Response::html(
            $this->theme->render(
                'ministries.show',
                ['ministry' => $ministry],
            ),
        );
    }
}
