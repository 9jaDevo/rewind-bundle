<?php

declare(strict_types=1);

use Acencyril\RewindBundle\Controller\RewindController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

// Import under your admin: rewind: { resource: '@RewindBundle/config/routes.php', prefix: /admin/ai }
return static function (RoutingConfigurator $routes): void {
    $routes->add('rewind_index', '/undo')->controller([RewindController::class, 'index'])->methods(['GET']);
    $routes->add('rewind_undo_run', '/undo/run')->controller([RewindController::class, 'undoRun'])->methods(['POST']);
    $routes->add('rewind_undo', '/undo/{id}')->controller([RewindController::class, 'undo'])->methods(['POST'])->requirements(['id' => '[a-f0-9]{12}']);
};
