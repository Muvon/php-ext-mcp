<?php

declare(strict_types=1);

use Mcp\Client;
use Swoole\Coroutine;

require __DIR__ . '/bootstrap.php';
if (!extension_loaded('swoole')) {
    throw new RuntimeException('The Swoole test requires ext-swoole');
}
// The extension waits on its readiness descriptor; it does not depend on Swoole's PHP function hooks.
Coroutine::set(['hook_flags' => 0]);
Swoole\Coroutine\run(static function (): void {
    $ticks = 0;
    $active = true;
    Coroutine::create(static function () use (&$active, &$ticks): void {
        while ($active) {
            Coroutine::sleep(0.01);
            ++$ticks;
        }
    });
    try {
        // A deliberately slow peer. A blocking native read would prevent both
        // the timer and the other client coroutine from running.
        $script = <<<'PEER'
            $meta = (object) ['io.modelcontextprotocol/serverInfo' => (object) ['name'=>'fixture','version'=>'1']];
            while (($line = fgets(STDIN)) !== false) {
                $req = json_decode($line);
                usleep(120000);
                $res = $req->method === 'server/discover'
                    ? ['supportedVersions'=>['2026-07-28'],'capabilities'=>(object) [],'_meta'=>$meta]
                    : ['tools'=>[]];
                echo json_encode(['id'=>$req->id,'jsonrpc'=>'2.0','result'=>$res+['resultType'=>'complete','ttlMs'=>0,'cacheScope'=>'private']]), "\n";
            }
            PEER;
        $c = Client::stdio([PHP_BINARY, '-n', '-r', $script], timeout: 3);
        if ($c->listTools()->tools !== [] || $ticks < 3) {
            throw new RuntimeException("Swoole reactor stalled; ticks=$ticks");
        }
        $c->close();
    } finally {
        $active = false;
    }
});
echo "Swoole coroutine scheduling passed\n";
