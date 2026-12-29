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

class UserCreditManager
{

    public static function checkGlobalCredit($id_user)
    {
        $modelUser = User::model()->findByPk((int) $id_user);

        $userCredit          = $modelUser->typepaid == 1
        ? $modelUser->credit = $modelUser->credit + $modelUser->creditlimit
        : $modelUser->credit;

        if ($modelUser->id_user > 1) {
            $modelAgent           = User::model()->findByPk((int) $modelUser->id_user);
            $agentCredit          = $modelAgent->typepaid == 1
            ? $modelAgent->credit = $modelAgent->credit + $modelAgent->creditlimit
            : $modelAgent->credit;
        }
        if ($userCredit <= 0 || (isset($agentCredit) && $agentCredit <= 0)) {
            return false;
        } else {
            return true;
        }

    }

    // The description is the legacy gateway prefix plus the provider payment ID.
    public static function creditConfirmedPayment($idUser, $amount, $description, $icepayOrder = null)
    {
        $db = Yii::app()->db;
        $transaction = $db->beginTransaction();
        try {
            // Lock an existing row before the first consistent read, even for a first refill.
            $sql = 'SELECT id FROM pkg_user WHERE id = :id';
            if ($db->driverName === 'mysql') {
                $sql .= ' FOR UPDATE';
            }
            $id = $db->createCommand($sql)->queryScalar([':id' => (int) $idUser]);
            if (!$id) {
                throw new RuntimeException('Missing payment beneficiary');
            }

            // Refill::beforeSave appends a comma followed by the old balance.
            if (Refill::model()->exists('id_user = :id AND (description = :key OR description LIKE :prefix)', [
                ':id' => $id, ':key' => $description, ':prefix' => $description . ',%',
            ])) {
                $transaction->commit();
                return false;
            }
            if ($icepayOrder !== null && RefillIcepay::model()->deleteByPk((int) $icepayOrder,
                'id_user = :id AND credit = :credit', [':id' => $id, ':credit' => $amount]) !== 1) {
                $transaction->commit();
                return false;
            }

            $user = User::model()->findByPk($id);
            $refill = new Refill;
            $refill->id_user = $id;
            $refill->credit = $amount;
            $refill->payment = 1;
            $refill->description = $description;
            $user->credit += $amount;
            if (!$refill->save() || !$user->save()) {
                throw new RuntimeException('Payment persistence failed');
            }
            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->active) {
                $transaction->rollback();
            }
            throw new CHttpException(500, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }

        self::notifyConfirmedPayment($refill, $description);
        return true;
    }

    public static function notifyConfirmedPayment($refill, $description, $mailAmount = null)
    {
        $id = $refill->id_user;
        $amount = $mailAmount ?? $refill->credit;
        try {
            $mail = new Mail(Mail::$TYPE_REFILL, $id);
            $mail->replaceInEmail(Mail::$ITEM_ID_KEY, $refill->id);
            $mail->replaceInEmail(Mail::$ITEM_AMOUNT_KEY, $amount);
            $mail->replaceInEmail(Mail::$DESCRIPTION, $description);
            $mail->send();
        } catch (Throwable $e) {
            Yii::log('Refill email failed for refill ' . $refill->id, 'error');
        }
        try {
            ServicesProcess::checkIfServiceToPayAfterRefill($id);
        } catch (Throwable $e) {
            Yii::log('Service processing failed for refill ' . $refill->id, 'error');
        }
    }

    public static function settlePendingRefill($refill, $description)
    {
        $db = Yii::app()->db;
        $transaction = $db->beginTransaction();
        try {
            $updated = $db->createCommand(
                'UPDATE pkg_refill SET payment = 1, description = :description '
                . 'WHERE id = :id AND payment = 0 AND id_user = :user AND credit = :credit '
                . 'AND invoice_number = :invoice'
            )->execute([
                ':description' => $description,
                ':id'          => (int) $refill->id,
                ':user'        => (int) $refill->id_user,
                ':credit'      => $refill->credit,
                ':invoice'     => $refill->invoice_number,
            ]);
            if ($updated !== 1) {
                $transaction->rollBack();
                return false;
            }

            $credited = $db->createCommand('UPDATE pkg_user SET credit = COALESCE(credit, 0) + :credit WHERE id = :id')
                ->execute([':credit' => $refill->credit, ':id' => (int) $refill->id_user]);
            if ($credited !== 1) {
                throw new RuntimeException('Payment beneficiary balance was not updated');
            }

            $transaction->commit();
            return true;
        } catch (Throwable $e) {
            if ($transaction->active) {
                $transaction->rollBack();
            }
            throw $e;
        }
    }

    public static function releaseUserCredit($id_user, $credit, $description, $paymount_type = 1, $code = 0)
    {

        /*
        paymount_type
        0 - remove credit and try add in refill
        1 - add credit and try add in refill
        2 - add credit but NOT add in refill
         */
        $modelUser = User::model()->findByPk((int) $id_user);

        $signal = $paymount_type == 1 ? '+' : '-';

        $actualCredit = $modelUser->credit;
        //release the credit
        if ($credit < 0) {
            $modelUser->credit += $credit;
        } elseif ($paymount_type == 0) {
            $modelUser->credit -= $credit;
        } else {
            $modelUser->credit += $credit;
        }

        //add the refill
        if ($paymount_type != 2) {
            $res = UserCreditManager::insertRefill($id_user, $credit, $description, $code, $actualCredit, $signal);
            if ($res == true) {
                $modelUser->save();
            }
        } else {
            $modelUser->save();
            $mail = new Mail(Mail::$TYPE_REFILL, $id_user);
            $mail->replaceInEmail(Mail::$ITEM_ID_KEY, $id_user);
            $mail->replaceInEmail(Mail::$ITEM_AMOUNT_KEY, $credit);
            $mail->replaceInEmail(Mail::$DESCRIPTION, $description);
            $mail->send();
        }

        ServicesProcess::checkIfServiceToPayAfterRefill($id_user);
    }

    public static function insertRefill($id_user, $credit, $description, $code, $actualCredit, $signal)
    {

        //check if already exists refill with code
        if (strlen($code) > 0 && $code > 0) {
            $modelRefill = Refill::model()->find("description LIKE '%$code%' AND id_user = $id_user");

            if (isset($modelRefill->id)) {
                if ($modelRefill->payment == 0) {
                    //marca recarga como pago
                    $modelRefill->payment = 1;
                    $modelRefill->save();

                }
                return false;
            }
        }

        //add new refill
        $modelRefill              = new Refill;
        $modelRefill->id_user     = $id_user;
        $modelRefill->credit      = $signal == '-' ? $credit * -1 : $credit;
        $modelRefill->description = $description;
        $modelRefill->payment     = 1;
        $modelRefill->save();

        $mail = new Mail(Mail::$TYPE_REFILL, $id_user);
        $mail->replaceInEmail(Mail::$ITEM_ID_KEY, $modelRefill->id);
        $mail->replaceInEmail(Mail::$ITEM_AMOUNT_KEY, $credit);
        $mail->replaceInEmail(Mail::$DESCRIPTION, $description);
        $mail->send();

        return true;
    }
}
