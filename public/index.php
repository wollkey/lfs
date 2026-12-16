<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use App\Http\BadRequest;
use App\Http\Controller\CeremonyController;
use App\Http\Controller\FactsController;
use App\Http\Controller\FilmController;
use App\Http\Controller\FilmsController;
use App\Http\Controller\IngestController;
use App\Http\Controller\MemberController;
use App\Http\Controller\OverviewController;
use App\Http\Controller\RoundController;
use App\Http\Controller\TelegramWebhookController;
use App\Http\Controller\WrappedController;
use App\Http\NotFound;
use App\Persistence\Connection;
use App\Statistics\Ceremony\Ceremony;
use App\Statistics\Statistics;
use App\Statistics\Wrapped\Wrapped;
use App\Telegram\Inbox\Capture;
use App\Telegram\Inbox\MessageLog;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;

$isProd = (getenv('APP_ENV') ?: 'dev') === 'prod';

$databasePath = getenv('LFS_DATABASE') ?: dirname(__DIR__).'/data/lfs.sqlite';
$pdo = $isProd
    ? Connection::openReadOnly($databasePath)
    : Connection::open($databasePath);
$stats = new Statistics($pdo);
$ceremony = new Ceremony($pdo, $stats, dirname(__DIR__).'/data/ceremony');

$controllers = [
    OverviewController::class => new OverviewController($stats),
    MemberController::class => new MemberController($stats),
    RoundController::class => new RoundController($stats),
    FilmController::class => new FilmController($stats),
    FilmsController::class => new FilmsController($stats),
    FactsController::class => new FactsController($stats),
    WrappedController::class => new WrappedController(new Wrapped($pdo, $stats), $ceremony),
    CeremonyController::class => new CeremonyController($ceremony),
];

if (!$isProd) {
    $controllers[IngestController::class] = new IngestController(dirname(__DIR__).'/data');
}

$telegramSecret = getenv('TELEGRAM_WEBHOOK_SECRET') ?: null;
if ($telegramSecret !== null) {
    $telegramChatId = getenv('TELEGRAM_CHAT_ID') ?: null;
    $controllers[TelegramWebhookController::class] = new TelegramWebhookController(
        new Capture($telegramChatId === null ? null : (int) $telegramChatId),
        new MessageLog(dirname(__DIR__).'/var/telegram'),
        $telegramSecret,
    );
}

$routes = require dirname(__DIR__).'/config/routes.php';
$context = new RequestContext(method: $_SERVER['REQUEST_METHOD'] ?? 'GET');
$matcher = new UrlMatcher($routes, $context);

header('Content-Type: application/json; charset=utf-8');

try {
    $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
    $params = $matcher->match($path);

    $class = $params['_controller'];
    unset($params['_controller'], $params['_route']);

    $data = $controllers[$class](...array_values($params));
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
} catch (ResourceNotFoundException|NotFound $e) {
    http_response_code(404);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (BadRequest $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    http_response_code(500);
    echo json_encode(['error' => 'Server error'], JSON_UNESCAPED_UNICODE);
}
