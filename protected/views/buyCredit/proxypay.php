<?php
$label = static function ($key) {
    return CHtml::encode(Yii::t('zii', $key));
};
$issued = isset($order['reference_id']);
$paid = isset($order['payment_id']);
$expires = $issued ? strtotime($order['expires_at'] . ' UTC') : 0;
$pending = $issued && !$paid && $expires > time();
?>
<!doctype html>
<html lang="<?= CHtml::encode(Yii::app()->language) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if ($pending): ?><meta http-equiv="refresh" content="15"><?php endif ?>
<title>ProxyPay · Multicaixa</title>
<style>
body{margin:0;background:#f1f5f9;color:#19334b;font:16px system-ui,sans-serif}
main{max-width:410px;margin:8vh auto;padding:28px;background:white;border-radius:16px;box-shadow:0 6px 30px #1232}
h1{margin:0;font-size:26px}small{color:#426077}dl{margin:24px 0}
dt{font-size:14px;color:#52667b}dd{margin:4px 0 16px;font-size:20px;font-variant-numeric:tabular-nums}
p,button{padding:14px;border-radius:8px;text-align:center;background:#fff2cd;color:#704600}
button{border:0;width:100%;font:inherit;background:#1267aa;color:white;cursor:pointer}
.paid{background:#dcfce7;color:#166534}
</style>
</head>
<body><main>
<small>ProxyPay</small><h1>Multicaixa</h1>
<?php if ($order['sandbox']): ?><p><?= $label('Test mode - no balance will be added.') ?></p><?php endif ?>
<dl>
<?php if ($issued): ?>
<dt><?= $label('Multicaixa entity') ?></dt><dd><?= sprintf('%05d', $order['entity_id']) ?></dd>
<dt><?= $label('Payment reference') ?></dt><dd><strong><?= implode(' ', str_split(sprintf('%09d', $order['reference_id']), 3)) ?></strong></dd>
<?php endif ?>
<dt><?= $label('Amount') ?></dt><dd><?= number_format($order['amount'], 2, ',', ' ') ?> Kz</dd>
<?php if (!$order['sandbox']): ?>
<dt><?= $label('Credit') ?></dt><dd><?= number_format($order['credit'], 2, ',', ' ') ?> Kz</dd>
<?php endif ?>
<?php if ($issued): ?>
<dt><?= $label('Expiration date') ?></dt><dd><?= gmdate('d/m/Y H:i:s', $expires + 3600) ?> (UTC+1)</dd>
<?php endif ?>
</dl>
<?php if (!$issued): ?>
<?= CHtml::beginForm($this->createUrl('buyCredit/method', ['id_method' => $order['id_method'], 'amount' => $order['amount']]), 'post') ?>
<?php if (!Yii::app()->request->enableCsrfValidation): ?>
<?= CHtml::hiddenField(Yii::app()->request->csrfTokenName, Yii::app()->request->csrfToken) ?>
<?php endif ?>
<button name="confirm_proxy" value="1"><?= $label('Generate reference') ?></button>
<?= CHtml::endForm() ?>
<?php else: ?>
<p class="<?= $paid ? 'paid' : '' ?>"><?= $label($paid ? 'Paid' : ($pending ? 'Pending' : 'Reference expired')) ?></p>
<?php endif ?>
</main></body></html>
