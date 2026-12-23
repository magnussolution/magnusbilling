<?php
/**
 * Nano (XNO) deposits for the cryptocurrency payment method, read straight from a Nano node.
 *
 * A wallet line `XNO(NANO)=>nano_...` needs no exchange account: Nano has no fees, so the
 * exact amount shown to the customer is the amount the account receives, and the node's
 * public RPC tells us every payment to the address. Each deposit is returned in the shape
 * CryptocurrencyCommand already matches (amount, txId, coin, insertTime).
 *
 * 1 XNO = 10^30 raw. Amounts are cut to 6 decimals, the precision the payment page asks for,
 * by string slicing, so no bcmath or gmp is needed.
 */
class NanoPayment
{
    const DEFAULT_RPC = 'https://node.somenano.com/proxy';
    const RAW_DECIMALS = 30;
    const SHOWN_DECIMALS = 6;
    const USER_AGENT = 'MagnusBilling';

    public static function isCurrency($currency)
    {
        return strtoupper(trim(strtok((string) $currency, '('))) === 'XNO';
    }

    public static function isAddress($address)
    {
        return (bool) preg_match('/^(nano|xrb)_[13][13456789abcdefghijkmnopqrstuwxyz]{59}$/D', (string) $address);
    }

    /** Address configured for $currency in the method's `CURRENCY(NETWORK)=>address|...` list. */
    public static function walletAddress($wallets, $currency)
    {
        foreach (explode('|', (string) $wallets) as $wallet) {
            $data = explode('=>', $wallet, 2);
            if (count($data) === 2 && trim($data[0]) === trim((string) $currency)) {
                $address = trim($data[1]);
                return self::isAddress($address) ? $address : null;
            }
        }
        return null;
    }

    /** Raw amount to XNO with 6 decimals, e.g. "6802712000000000000000000000000" -> "6.802712". */
    public static function rawToXno($raw)
    {
        $raw = ltrim(trim((string) $raw), '0');
        if ($raw === '' || !ctype_digit($raw)) {
            return '0.000000';
        }
        $raw = str_pad($raw, self::RAW_DECIMALS + 1, '0', STR_PAD_LEFT);
        $whole = substr($raw, 0, -self::RAW_DECIMALS);
        $fraction = substr($raw, -self::RAW_DECIMALS, self::SHOWN_DECIMALS);
        return $whole . '.' . $fraction;
    }

    /** Receives already pocketed, from `account_history` with `raw: true`. */
    public static function parseHistory($response)
    {
        $history = isset($response['history']) && is_array($response['history']) ? $response['history'] : [];
        $deposits = [];
        foreach ($history as $block) {
            if (!is_array($block) || (isset($block['confirmed']) && $block['confirmed'] !== 'true')) {
                continue;
            }
            $type = isset($block['type']) ? $block['type'] : '';
            $subtype = isset($block['subtype']) ? $block['subtype'] : '';
            if ($type === 'state' && $subtype === 'receive') {
                $hash = isset($block['link']) ? $block['link'] : '';
            } elseif ($type === 'receive' || $type === 'open') {
                $hash = isset($block['source']) ? $block['source'] : '';
            } else {
                continue;
            }
            $deposit = self::deposit($hash, isset($block['amount']) ? $block['amount'] : '0',
                isset($block['local_timestamp']) ? $block['local_timestamp'] : 0);
            if ($deposit) {
                $deposits[] = $deposit;
            }
        }
        return $deposits;
    }

    /** Sends not pocketed yet, from `receivable` with `source: true`, timed by `blocks_info`. */
    public static function parseReceivable($receivable, $blocksInfo)
    {
        $blocks = isset($receivable['blocks']) && is_array($receivable['blocks']) ? $receivable['blocks'] : [];
        $info = isset($blocksInfo['blocks']) && is_array($blocksInfo['blocks']) ? $blocksInfo['blocks'] : [];
        $deposits = [];
        foreach ($blocks as $hash => $entry) {
            $details = isset($info[$hash]) ? $info[$hash] : [];
            if (!isset($details['confirmed']) || $details['confirmed'] !== 'true') {
                continue;
            }
            $amount = is_array($entry) ? (isset($entry['amount']) ? $entry['amount'] : '0') : $entry;
            $deposit = self::deposit($hash, $amount, isset($details['local_timestamp']) ? $details['local_timestamp'] : 0);
            if ($deposit) {
                $deposits[] = $deposit;
            }
        }
        return $deposits;
    }

    /**
     * Confirmed deposits to $address made at or after $since (unix seconds), newest first.
     * The txId is the sender's send-block hash, the same before and after the wallet pockets it.
     */
    public static function deposits($address, $since, $rpcUrl = self::DEFAULT_RPC)
    {
        $deposits = self::parseHistory(self::rpc($rpcUrl, [
            'action' => 'account_history', 'account' => $address, 'count' => '100', 'raw' => 'true',
        ]));
        $receivable = self::rpc($rpcUrl, [
            'action' => 'receivable', 'account' => $address, 'count' => '100', 'source' => 'true',
        ]);
        if (isset($receivable['blocks']) && is_array($receivable['blocks']) && $receivable['blocks']) {
            $blocksInfo = self::rpc($rpcUrl, ['action' => 'blocks_info', 'hashes' => array_keys($receivable['blocks'])]);
            $deposits = array_merge($deposits, self::parseReceivable($receivable, $blocksInfo));
        }
        return self::since($deposits, $since);
    }

    public static function since($deposits, $since)
    {
        $recent = [];
        foreach ($deposits as $deposit) {
            if ($deposit->insertTime > 0 && $deposit->insertTime >= $since * 1000) {
                $recent[] = $deposit;
            }
        }
        return $recent;
    }

    /** XNO for $amount of $fiat (USD, BRL, EUR, ...) at CoinGecko's current price, or null. */
    public static function convert($fiat, $amount)
    {
        $fiat = strtolower(trim((string) $fiat));
        if (!preg_match('/^[a-z]{3,4}$/D', $fiat)) {
            return null;
        }
        $curl = curl_init('https://api.coingecko.com/api/v3/simple/price?ids=nano&vs_currencies=' . $fiat);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => self::USER_AGENT, // CoinGecko answers 403 without one
        ]);
        $body = json_decode((string) curl_exec($curl), true);
        $price = isset($body['nano'][$fiat]) ? (float) $body['nano'][$fiat] : 0.0;
        return $price > 0 ? (float) $amount / $price : null;
    }

    private static function deposit($hash, $raw, $time)
    {
        if (!preg_match('/^[0-9A-F]{64}$/iD', (string) $hash)) {
            return null;
        }
        return (object) [
            'amount' => self::rawToXno($raw),
            'txId' => strtoupper($hash),
            'coin' => 'XNO',
            'insertTime' => 1000 * (int) $time,
        ];
    }

    private static function rpc($url, array $body)
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        ]);
        $response = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $data = json_decode((string) $response, true);
        if ($status !== 200 || !is_array($data) || isset($data['error'])) {
            throw new RuntimeException('Nano RPC ' . $body['action'] . ' failed (HTTP ' . $status . ')');
        }
        return $data;
    }
}
