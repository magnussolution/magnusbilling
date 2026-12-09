<?php
    /**
     * =======================================
     * ###################################
     * MagnusBilling
     *
     * @package MagnusBilling
     * @author Adilson Leffa Magnus.
     * @copyright Copyright (C) 2005 - 2023 MagnusSolution. All rights reserved.
     * ###################################
     *
     * This software is released under the terms of the GNU Lesser General Public License v2.1
     * A copy of which is available from http://www.gnu.org/copyleft/lesser.html
     *
     * Please submit bug reports, patches, etc to https://github.com/magnusbilling/mbilling/issues
     * =======================================
     * Magnusbilling.com <info@magnusbilling.com>
     *
     */
    $paypalCheckout = PaypalPayment::checkoutData($modelMethodPay, $modelUser, $_GET['amount'],
        Yii::app()->session['currency'], $reference);
?>
<div id="load" ><?php echo Yii::t('zii', 'Please wait while loading...') ?></div>

<script languaje="JavaScript">
    window.onload = function () {
        var form = document.getElementById("buyForm");
        form.submit();
    };
</script>

<form method="POST" action="<?php echo CHtml::encode($modelMethodPay->url) ?>" target="_parent" id="buyForm">
    <input type="hidden" name="custom" value="<?php echo CHtml::encode($paypalCheckout['custom']) ?>">
    <input type="hidden" name="charset" value="UTF-8">
    <input type="hidden" name="cmd" value="_xclick">
    <input type="hidden" name="business" value="<?php echo CHtml::encode($modelMethodPay->username) ?>">
    <input type="hidden" name="item_name" value="user,                                                       <?php echo CHtml::encode($modelUser->username) ?>">
    <input type="hidden" name="item_number" value="<?php echo CHtml::encode($reference) ?>">
    <input type="hidden" name="amount" value="<?php echo CHtml::encode($paypalCheckout['amount']) ?>">
    <input type="hidden" name="no_shipping" value="1">
    <input type="hidden" name="return" value="<?php echo CHtml::encode(Yii::app()->createAbsoluteUrl('site/index')) ?>">
    <input type="hidden" name="currency_code" value="<?php echo CHtml::encode($paypalCheckout['currency']) ?>">
    <input type="hidden" name="lc" value="<?php echo CHtml::encode($modelUser->language) ?>">
    <input type="hidden" name="bn" value="PP-BuyNowBF">
    <input type="hidden" name="first_name" value="<?php echo CHtml::encode($modelUser->firstname) ?>">
    <input type="hidden" name="last_name" value="<?php echo CHtml::encode($modelUser->lastname) ?>">
    <input type="hidden" name="address1" value="<?php echo CHtml::encode($modelUser->address) ?>">
    <input type="hidden" name="city" value="<?php echo CHtml::encode($modelUser->city) ?>">
    <input type="hidden" name="state" value="<?php echo CHtml::encode($modelUser->state) ?>">
    <input type="hidden" name="zip" value="<?php echo CHtml::encode($modelUser->zipcode) ?>">
    <input type="hidden" name="night_phone_a" value="<?php echo CHtml::encode($modelUser->phone) ?>">
    <input type="hidden" name="email" value="<?php echo CHtml::encode($modelUser->email) ?>">
    <input type="hidden" name="notify_url" value="<?php echo CHtml::encode($paypalCheckout['notify_url']) ?>">
 </form>