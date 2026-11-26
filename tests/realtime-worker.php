<?php

use App\Events\ChatChanged;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Broadcasting\Broadcaster as BroadcasterContract;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $exception): never {
    fwrite(STDERR, 'Realtime crash fixture failed: '.$exception->getMessage().PHP_EOL);
    exit(1);
});

function realtimeAssert(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$token = (string) getenv('NEXA_REALTIME_TOKEN');
$normalize = fn (string $path): string => strtolower(str_replace('\\', '/', $path));
$root = realpath(base_path('artifacts'));
$actual = realpath(DB::connection()->getDatabaseName());
$expected = $root ? $root.'/realtime-'.$token.'.sqlite' : '';
realtimeAssert((bool) preg_match('/\A[0-9]{14,30}\z/D', $token), 'Invalid realtime fixture token.');
realtimeAssert(app()->environment('testing') && config('database.default') === 'sqlite' && $actual && $normalize($actual) === $normalize($expected), 'An isolated realtime fixture database is required.');
$directory = realpath(storage_path());
realtimeAssert($directory && $normalize($directory) === $normalize(substr($expected, 0, -7).'-storage'), 'Separate realtime private storage is required.');
realtimeAssert(config('mail.default') === 'array' && config('broadcasting.default') === 'reverb' && config('broadcasting.connections.reverb.options.host') === '127.0.0.1' && config('broadcasting.connections.reverb.key') === 'fixture-key-'.$token, 'Only local synthetic transports are permitted.');
realtimeAssert(in_array(config('queue.connections.database.connection'), [null, 'sqlite'], true), 'The outbox must share the fixture database.');
$action = $argv[1] ?? '';
if ($action === 'boundary') {
    echo json_encode(['last_job' => (int) DB::table('jobs')->max('id')], JSON_THROW_ON_ERROR);
    exit(0);
}
$phase = $argv[2] ?? '';
$messageId = filter_var($argv[3] ?? '', FILTER_VALIDATE_INT);
realtimeAssert(in_array($phase, ['before', 'after', 'ack'], true) && $messageId > 0, 'Invalid crash fixture boundary.');
$statePath = $directory.'/crash-'.$phase.'-'.$messageId.'.json';
$marker = $statePath.'.ready';
if ($action === 'prepare') {
    realtimeAssert(! file_exists($statePath), 'This crash fixture already exists.');
    $minimum = filter_var($argv[4] ?? '', FILTER_VALIDATE_INT);
    realtimeAssert($minimum !== false && $minimum >= 0, 'A queue boundary is required.');
    $state = DB::transaction(function () use ($messageId, $minimum, $phase, $marker, $token): array {
        $message = DB::table('messages')->find($messageId);
        realtimeAssert($message && ! $message->private, 'A persisted public fixture message is required.');
        foreach (DB::table('jobs')->where('id', '>', $minimum)->orderBy('id')->get() as $job) {
            $payload = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR);
            if (($payload['data']['commandName'] ?? null) !== BroadcastEvent::class) {
                continue;
            }
            $command = unserialize($payload['data']['command'] ?? '', ['allowed_classes' => [BroadcastEvent::class, ChatChanged::class]]);
            if (! $command instanceof BroadcastEvent || ! $command->event instanceof ChatChanged || $command->event->conversationId !== $message->conversation_id || $command->event->staffOnly) {
                continue;
            }
            realtimeAssert(Str::isUuid($payload['uuid'] ?? ''), 'Invalid outbox identity.');
            $queue = 'realtime-crash-'.$phase.'-'.$messageId;
            DB::table('jobs')->where('id', $job->id)->update(['queue' => $queue]);

            return ['token' => $token, 'phase' => $phase, 'message' => $messageId, 'conversation' => $message->conversation_id, 'sender' => $message->sender_id, 'client_key' => $message->client_key, 'uuid' => $payload['uuid'], 'queue' => $queue, 'marker' => $marker];
        }
        throw new RuntimeException('The message has no matching durable invalidation.');
    });
    realtimeAssert(file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX) !== false, 'Cannot store fixture metadata.');
    echo json_encode($state, JSON_THROW_ON_ERROR);
    exit(0);
}
realtimeAssert(is_file($statePath), 'Missing crash fixture metadata.');
$state = json_decode(file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
realtimeAssert($state['token'] === $token && $state['phase'] === $phase && $state['message'] === $messageId && $state['marker'] === $marker && Str::isUuid($state['uuid']), 'Crash fixture identity changed.');
$jobs = fn () => DB::table('jobs')->where('queue', $state['queue'])->get()->filter(fn ($job): bool => json_decode($job->payload, true)['uuid'] === $state['uuid'])->values();
if ($action === 'inspect') {
    echo json_encode(['jobs' => $jobs()->map(fn ($job): array => ['id' => $job->id, 'attempts' => $job->attempts, 'reserved_at' => $job->reserved_at, 'available_at' => $job->available_at])->all(), 'messages' => DB::table('messages')->where('conversation_id', $state['conversation'])->where('sender_id', $state['sender'])->where('client_key', $state['client_key'])->count(), 'failed' => DB::table('failed_jobs')->where('uuid', $state['uuid'])->count()], JSON_THROW_ON_ERROR);
    exit(0);
}
if ($action === 'reclaim') {
    $count = 0;
    foreach ($jobs() as $job) {
        $count += DB::table('jobs')->where('id', $job->id)->update(['reserved_at' => time() - (int) config('queue.connections.database.retry_after') - 1, 'available_at' => time() - 1]);
    }
    echo json_encode(['reclaimed' => $count], JSON_THROW_ON_ERROR);
    exit(0);
}
realtimeAssert(in_array($action, ['work', 'recover'], true), 'Unknown realtime fixture action.');
$barrier = function () use ($marker, $state): never {
    $bytes = json_encode(['pid' => getmypid(), 'phase' => $state['phase'], 'message' => $state['message'], 'uuid' => $state['uuid']], JSON_THROW_ON_ERROR);
    realtimeAssert(file_put_contents($marker.'.tmp', $bytes, LOCK_EX) === strlen($bytes) && rename($marker.'.tmp', $marker), 'Cannot publish the worker barrier.');
    $deadline = microtime(true) + 30;
    while (microtime(true) < $deadline) {
        usleep(50000);
    }
    throw new RuntimeException('The parent did not terminate the barrier worker.');
};
$processed = [];
Queue::after(function (JobProcessed $event) use ($state, $action, $phase, $barrier, &$processed): void {
    if ($event->job->uuid() !== $state['uuid']) {
        return;
    }
    realtimeAssert(! DB::table('jobs')->where('id', $event->job->getJobId())->exists(), 'The after-ack barrier ran before acknowledgement.');
    $processed[] = ['uuid' => $event->job->uuid(), 'attempts' => $event->job->attempts()];
    if ($action === 'work' && $phase === 'ack') {
        $barrier();
    }
});
if ($action === 'work') {
    $real = Broadcast::connection('reverb');
    $probe = new class($real, $phase, $barrier, $state['conversation']) extends Broadcaster
    {
        public function __construct(private BroadcasterContract $real, private string $phase, private Closure $barrier, private int $conversation) {}

        public function auth(mixed $request): mixed
        {
            return $this->real->auth($request);
        }

        public function validAuthenticationResponse(mixed $request, mixed $result): mixed
        {
            return $this->real->validAuthenticationResponse($request, $result);
        }

        public function broadcast(array $channels, mixed $event, array $payload = []): void
        {
            realtimeAssert($event === 'chat.updated' && $payload['conversation_id'] === $this->conversation, 'Unexpected broadcast at the worker barrier.');
            if ($this->phase === 'before') {
                ($this->barrier)();
            }
            $this->real->broadcast($channels, $event, $payload);
            if ($this->phase === 'after') {
                ($this->barrier)();
            }
        }
    };
    Broadcast::extend('crash-probe', fn () => $probe);
    config(['broadcasting.default' => 'crash-probe', 'broadcasting.connections.crash-probe' => ['driver' => 'crash-probe']]);
}
$app->make(Kernel::class)->call('queue:work', ['connection' => 'database', '--queue' => $state['queue'], '--once' => true, '--sleep' => 0, '--tries' => 1, '--no-interaction' => true]);
echo json_encode(['processed' => $processed], JSON_THROW_ON_ERROR);
