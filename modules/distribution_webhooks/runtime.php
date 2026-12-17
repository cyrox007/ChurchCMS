<?php

declare(strict_types=1);

use ChurchCMS\App\Middlewares\CsrfMiddleware;
use ChurchCMS\App\Middlewares\RequireAdminMiddleware;
use ChurchCMS\App\Services\AdminNavigationRegistry;
use ChurchCMS\Core\DistributionEventRegistry;
use ChurchCMS\Core\ModuleRuntimeLoader;
use ChurchCMS\Core\ModuleRuntimeProvider;
use ChurchCMS\Core\Router;
use ChurchCMS\Modules\DistributionWebhooks\DistributionWebhookAdminController;
use ChurchCMS\Modules\DistributionWebhooks\DistributionWebhookDeliveryRepository;
use ChurchCMS\Modules\DistributionWebhooks\DistributionWebhookEndpointRepository;
use ChurchCMS\Modules\DistributionWebhooks\LazyDistributionWebhookListener;
use ChurchCMS\Modules\Publications\PublicationStore;
use ChurchCMS\Modules\Publications\PublicationsCapability;

foreach ([
    'DistributionWebhookEndpoint.php',
    'DistributionWebhookEndpointStore.php',
    'DistributionWebhookDeliveryStore.php',
    'DistributionWebhookEndpointRepository.php',
    'DistributionWebhookDeliveryRepository.php',
    'DistributionWebhookTransport.php',
    'DistributionWebhookHttpClient.php',
    'DistributionWebhookSignature.php',
    'DistributionWebhookService.php',
    'DistributionWebhookWorker.php',
    'DistributionWebhookAdminController.php',
    'LazyDistributionWebhookListener.php',
] as $file) {
    require_once __DIR__ . '/' . $file;
}

return new class implements ModuleRuntimeProvider {
    private ?LazyDistributionWebhookListener $listener = null;

    public function moduleId(): string
    {
        return 'distribution_webhooks';
    }

    public function capabilities(): array
    {
        return [
            'distribution.webhooks' => $this->listener(),
        ];
    }

    public function boot(): void
    {
        DistributionEventRegistry::register($this->listener());

        AdminNavigationRegistry::register(
            id: 'distribution_webhooks',
            label: 'Исходящие webhooks',
            route: 'admin_distribution_webhooks',
            permission: 'distribution_webhooks.read',
            priority: 24,
        );

        $router = Router::getInstance();
        $router->registerControllerFactory(
            DistributionWebhookAdminController::class,
            static fn(): DistributionWebhookAdminController => new DistributionWebhookAdminController(
                DistributionWebhookEndpointRepository::fromDatabase(),
                DistributionWebhookDeliveryRepository::fromDatabase(),
            ),
        );
        $router->add(
            'GET',
            '/admin/distribution-webhooks',
            [DistributionWebhookAdminController::class, 'index'],
            [RequireAdminMiddleware::class],
            'admin_distribution_webhooks',
        );
        $router->add(
            'POST',
            '/admin/distribution-webhooks',
            [DistributionWebhookAdminController::class, 'create'],
            [RequireAdminMiddleware::class, CsrfMiddleware::class],
            'admin_distribution_webhooks_create',
        );
        $router->add(
            'POST',
            '/admin/distribution-webhooks/{publicId}/enable',
            [DistributionWebhookAdminController::class, 'enable'],
            [RequireAdminMiddleware::class, CsrfMiddleware::class],
            'admin_distribution_webhooks_enable',
        );
        $router->add(
            'POST',
            '/admin/distribution-webhooks/{publicId}/disable',
            [DistributionWebhookAdminController::class, 'disable'],
            [RequireAdminMiddleware::class, CsrfMiddleware::class],
            'admin_distribution_webhooks_disable',
        );
    }

    private function listener(): LazyDistributionWebhookListener
    {
        return $this->listener ??= new LazyDistributionWebhookListener(
            static function (): PublicationStore {
                $capability = ModuleRuntimeLoader::capability(
                    'publications',
                    'publications.read',
                );
                if (!$capability instanceof PublicationsCapability) {
                    throw new \RuntimeException('Контракт публикаций недоступен.');
                }

                return $capability->store();
            },
        );
    }
};
