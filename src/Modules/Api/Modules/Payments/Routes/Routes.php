<?php

declare(strict_types=1);

namespace App\Modules\Api\Modules\Payments\Routes;

use App\Etc\Router;
use App\Modules\Api\Modules\Payments\Controller;

class Routes
{
    public function routes(Router $router): void
    {
        $router->addRoute('/api/payments/drivers', Controller::class, 'drivers', ['cors', 'jwt'], ['GET']);
        $router->addRoute('/api/payments', Controller::class, 'create', ['cors', 'jwt'], ['POST']);
        $router->addParamRoute('/api/payments/{id:int}', Controller::class, 'show', ['cors', 'jwt'], [], ['GET']);
        $router->addParamRoute('/api/payments/{id:int}/status', Controller::class, 'updateStatus', ['cors', 'jwt'], [], ['PATCH']);
        $router->addParamRoute('/api/payments/{id:int}/refund', Controller::class, 'refund', ['cors', 'jwt'], [], ['POST']);

        // Inbound provider webhooks (rate-limited, signature/API-verified — no JWT)
        $router->addRoute('/api/payments/webhooks/stripe', Controller::class, 'webhookStripe', ['cors', 'rate_limit'], ['POST']);
        $router->addRoute('/api/payments/webhooks/netopia', Controller::class, 'webhookNetopia', ['cors', 'rate_limit'], ['POST']);
    }
}
