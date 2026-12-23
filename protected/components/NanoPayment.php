<?php
/**
 * Nano (XNO) deposits for the cryptocurrency payment method, read straight from a Nano node.
 *
 * A wallet line `XNO(NANO)=>nano_...` needs no exchange account: Nano has no fees, so the
 * exact amount shown to the customer is the amount the account receives, and the node's
 * public RPC tells us every payment to the address. Each deposit is returned in the shape
 * CryptocurrencyCommand already matches (amount, txId, coin, insertTime).
 *
 * 1 XNO = 10^30 raw. Only exact six-decimal amounts qualify for automatic settlement,
 * using decimal strings to avoid rounding.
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
                return self::isAddress($address) ? preg_replace('/^xrb_/', 'nano_', $address) : null;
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
            if (!is_array($block) || ($block['confirmed'] ?? null) !== 'true') {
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

    // The receive timestamp can be much later than the original transfer.
    // Always resolve the send block, including for already pocketed funds.
    public static function confirmedSends($address, $hashes, $response)
    {
        $deposits = [];
        foreach ($hashes as $hash) {
            $block = $response['blocks'][$hash] ?? [];
            $contents = $block['contents'] ?? [];
            $destination = $contents['link_as_account'] ?? $contents['destination'] ?? '';
            if (($block['confirmed'] ?? null) !== 'true'
                || ($block['subtype'] ?? $contents['type'] ?? '') !== 'send'
                || !is_string($destination) || preg_replace('/^xrb_/', 'nano_', $destination) !== $address) {
                continue;
            }
            $deposit = self::deposit($hash, $block['amount'] ?? '', $block['local_timestamp'] ?? 0);
            if ($deposit) {
                $deposits[] = $deposit;
            }
        }
        return $deposits;
    }

    public static function deposits($address, $since, $rpcUrl = self::DEFAULT_RPC)
    {
        $history = self::rpc($rpcUrl, [
            'action' => 'account_history', 'account' => $address, 'count' => '100', 'raw' => 'true',
        ]);
        $hashes = array_column(self::parseHistory($history), 'txId');
        $pending = self::rpc($rpcUrl, [
            'action' => 'receivable', 'account' => $address, 'count' => '100', 'source' => 'true',
        ]);
        foreach (array_keys((array) ($pending['blocks'] ?? [])) as $hash) {
            if (preg_match('/^[0-9A-F]{64}$/iD', $hash)) {
                $hashes[] = strtoupper($hash);
            }
        }
        $deposits = [];
        foreach (array_chunk(array_unique($hashes), 100) as $batch) {
            $info = self::rpc($rpcUrl, ['action' => 'blocks_info', 'json_block' => 'true', 'hashes' => $batch]);
            $deposits = array_merge($deposits, self::confirmedSends($address, $batch, $info));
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
        $price = $body['nano'][$fiat] ?? null;
        if (curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200 || !is_numeric($price) || !is_finite((float) $price)) {
            return null;
        }
        return $price > 0 ? (float) $amount / $price : null;
    }

    private static function deposit($hash, $raw, $time)
    {
        if (!is_string($hash) || !preg_match('/^[0-9A-F]{64}$/iD', $hash)
            || !is_string($raw) || !preg_match('/^[1-9][0-9]{0,14}0{24}$/D', $raw)
            || !ctype_digit((string) $time) || $time <= 0 || $time > time()) {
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
        if (($data['error'] ?? '') === 'Account not found' && $body['action'] === 'account_history') {
            return [];
        }
        if ($status !== 200 || !is_array($data) || isset($data['error'])) {
            throw new RuntimeException('Nano RPC ' . $body['action'] . ' failed (HTTP ' . $status . ')');
        }
        return $data;
    }
}
