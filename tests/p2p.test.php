<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/PeerRooms.php';
$dir = sys_get_temp_dir().'/p2p-test-'.bin2hex(random_bytes(8));
$store = new PeerRooms($dir);
function check(bool $valid): void {
    if (!$valid) throw new RuntimeException('Échec ligne '.debug_backtrace()[0]['line']);
}
try {
    $request = fn($op, $data = [], $user = 0, $now = 100) => $store->request(['op'=>$op]+$data, $user, $now);
    check($request('create')['error'] === 403);
    $owner = $request('create', [], 42);
    $link = ['room'=>$owner['room']];
    check($request('listen', $link, 42)['error'] === 403);
    check($request('close', $owner, 7)['error'] === 403);
    check($request('join', $link + ['sdp'=>'bad'])['error'] === 400);
    $offer = ['sdp'=>"v=0\r\nm=application 9 UDP/DTLS/SCTP webrtc-datachannel\r\n"];
    $ticket = $request('join', $link + $offer);
    check($request('poll', $link + $ticket)['answer'] === null);
    check($request('poll', $link + ['ticket'=>'bad'])['error'] === 410);
    $peer = array_key_first($request('listen', $owner, 42)['offers']);
    $answer = $owner + ['peer'=>$peer] + $offer;
    check($request('answer', $answer, 42)['ok']);
    check($request('answer', $answer, 42)['error'] === 400);
    check($request('poll', $link + $ticket)['answer'] === $offer['sdp']);
    for ($i=0; $i<3; $i++) check(isset($request('join', $link + $offer)['ticket']));
    check($request('join', $link + $offer)['error'] === 429);
    check($request('close', $owner, 42)['ok']);
    check($request('poll', $link + $ticket)['error'] === 410);
    $owner = $request('create', [], 42);
    check($request('listen', $owner, 42, 160)['error'] === 410);
    $owner = $request('create', [], 42, 200);
    for ($t=250; $t<1100; $t+=50) check(isset($request('listen', $owner, 42, $t)['offers']));
    check($request('listen', $owner, 42, 1100)['error'] === 410);
    echo "P2P OK\n";
} finally {
    foreach (glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
