<?php

final class SipForward
{
    private const TARGETS = [
        'pjsip' => 'pkg_sip',
        'ivr' => 'pkg_ivr',
        'queue' => 'pkg_queue',
    ];

    public static function parse($raw)
    {
        if (!is_string($raw) || strlen($raw) > 100 || substr_count($raw, '|') !== 1) {
            return null;
        }
        [$type, $value] = explode('|', $raw);
        if (isset(self::TARGETS[$type])) {
            return preg_match('/\A[1-9][0-9]{0,9}\z/', $value) ? [$type, $value] : null;
        }
        $patterns = [
            'number' => '/\A\+?[0-9*#]+\z/',
            'group' => '/\A[\pL\pN_. -]{1,20}\z/u',
            'hangup' => '/\A[0-9]*\z/',
            'custom' => '~\A(?:SMS/[^@\x00-\x1f]+@[0-9]+|(?!SMS)[A-Za-z0-9_+*#./@:-]+(?:&[A-Za-z0-9_+*#./@:-]+)*)\z~',
        ];
        return isset($patterns[$type]) && preg_match($patterns[$type], $value) ? [$type, $value] : null;
    }

    // Both Yii and the AGI use the same owner-scoped lookup.
    public static function lookup($type)
    {
        if ($type === 'group') {
            return 'SELECT id, name FROM pkg_sip WHERE sip_group = ? AND id_user = ?';
        }
        if (!isset(self::TARGETS[$type])) {
            return null;
        }
        $columns = $type === 'pjsip' ? 'id, name, callerid, id_user, dial_timeout' : 'id';
        return "SELECT $columns FROM " . self::TARGETS[$type] . ' WHERE id = ? AND id_user = ? LIMIT 1';
    }
}
