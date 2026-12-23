<?php
// php protected/tests/NanoPaymentTest.php — no network calls, no database.
$root = dirname(__DIR__, 2);
require_once $root . '/protected/components/NanoPayment.php';

function checkNano($ok, $message)
{
    if (!$ok) {
        throw new Exception($message);
    }
    echo "PASS $message\n";
}

$address = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';
$wallets = 'BTC(BTC)=>bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq|XNO(NANO)=> ' . $address . ' |USDT(TRC20)=>TXYZ';

checkNano(NanoPayment::isCurrency('XNO(NANO)') && NanoPayment::isCurrency('xno') && !NanoPayment::isCurrency('BTC(BTC)'), 'XNO currency detection');
checkNano(NanoPayment::isAddress($address) && !NanoPayment::isAddress('nano_2' . substr($address, 6)) && !NanoPayment::isAddress($address . 'x'), 'Nano address format');
checkNano(NanoPayment::walletAddress($wallets, 'XNO(NANO)') === $address, 'address read from the wallet list');
checkNano(NanoPayment::walletAddress($wallets, 'BTC(BTC)') === null && NanoPayment::walletAddress($wallets, 'XNO(XNO)') === null, 'no address for other or missing entries');

checkNano(NanoPayment::rawToXno('6802712000000000000000000000000') === '6.802712', 'raw to XNO');
checkNano(NanoPayment::rawToXno('6802712999999999999999999999999') === '6.802712', 'dust below 0.000001 XNO is cut');
checkNano(NanoPayment::rawToXno('340282366920938463463374607431768211455') === '340282366.920938', '39-digit raw amount');
checkNano(NanoPayment::rawToXno('1000000000000000000000000') === '0.000001' && NanoPayment::rawToXno('2') === '0.000000', 'small amounts');
checkNano(NanoPayment::rawToXno('12a') === '0.000000', 'bad amount');
// The command compares with ==, as it does for Binance deposits: the page shows 4 decimals + 2 random digits.
checkNano(NanoPayment::rawToXno('6802712000000000000000000000000') == number_format(6.8027, 4) . '12', 'amount matches the page format');

$send = str_repeat('A', 64);
$legacy = str_repeat('b', 64);
$history = ['history' => [
    ['type' => 'state', 'subtype' => 'receive', 'link' => $send, 'amount' => '6802712000000000000000000000000', 'local_timestamp' => '1766500000', 'confirmed' => 'true'],
    ['type' => 'receive', 'source' => $legacy, 'amount' => '1000000000000000000000000000000', 'local_timestamp' => '1766500100', 'confirmed' => 'true'],
    ['type' => 'state', 'subtype' => 'send', 'link' => str_repeat('C', 64), 'amount' => '5', 'local_timestamp' => '1766500200', 'confirmed' => 'true'],
    ['type' => 'state', 'subtype' => 'receive', 'link' => str_repeat('D', 64), 'amount' => '5', 'local_timestamp' => '1766500300', 'confirmed' => 'false'],
]];
$parsed = NanoPayment::parseHistory($history);
checkNano(count($parsed) === 2 && $parsed[0]->txId === $send && $parsed[0]->amount === '6.802712' && $parsed[0]->insertTime === 1766500000000 && $parsed[0]->coin === 'XNO', 'state receive parsed by its send hash');
checkNano($parsed[1]->txId === strtoupper($legacy) && $parsed[1]->amount === '1.000000', 'legacy receive parsed by source');
checkNano(NanoPayment::parseHistory(['history' => '']) === [], 'a new account has "history": ""');

$a = str_repeat('1', 64);
$b = str_repeat('2', 64);
$block = ['local_timestamp' => '1766500400', 'confirmed' => 'true', 'amount' => '2500000000000000000000000000000',
    'subtype' => 'send', 'contents' => ['link_as_account' => $address]];
$info = ['blocks' => [$a => $block, $b => ['confirmed' => 'false'] + $block]];
$pending = NanoPayment::confirmedSends($address, [$a, $b], $info);
checkNano(count($pending) === 1 && $pending[0]->txId === $a && $pending[0]->amount === '2.500000' && $pending[0]->insertTime === 1766500400000, 'confirmed send timestamp and amount');
checkNano(NanoPayment::confirmedSends($address, [], []) === [], 'empty account');
foreach ([['contents'=>[]], ['subtype'=>'receive'], ['confirmed'=>null], ['local_timestamp'=>time()+3600],
    ['amount'=>'2500000000000000000000000000001']] as $change) {
    checkNano(!NanoPayment::confirmedSends($address, [$a], ['blocks'=>[$a=>$change + $block]]), 'reject invalid ' . key($change));
}
unset($history['history'][0]['confirmed']);
checkNano(count(NanoPayment::parseHistory($history)) === 1, 'missing confirmation rejected');

$recent = NanoPayment::since(array_merge($parsed, $pending), 1766500050);
checkNano(count($recent) === 2 && $recent[0]->txId === strtoupper($legacy) && $recent[1]->txId === $a, 'only deposits inside the 30-minute window');
checkNano(NanoPayment::convert('u$s', 10) === null, 'unknown fiat code is refused before any request');
