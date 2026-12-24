<?php
/**
 * Acoes do modulo "Voucher".
 *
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
 * 20/09/2012
 */

class VoucherController extends Controller
{
    public $attributeOrder        = 't.id';
    public $extraValues           = ['idUser' => 'username'];
    public $fieldsInvisibleClient = [
        'tag',
        'creationdate',
        'expirationdate',
        'used',
        'currency',
    ];
    public $fieldsInvisibleAgent = [
        'tag',
    ];

    public function init()
    {
        $this->instanceModel = new Voucher;
        $this->abstractModel = Voucher::model();
        $this->titleReport   = Yii::t('zii', 'Voucher');
        parent::init();
    }

    public function actionSample()
    {
        $this->abstractModel->sample();
    }

    public function actionSave()
    {

        if (Yii::app()->session['isClient']) {
            $idUser = (int) Yii::app()->session['id_user'];

            if (! $this->checkVoucherRateLimit($idUser)) {
                $this->success = false;
                $this->msg     = Yii::t('zii', 'Too many attempts. Please wait before trying again.');
                $this->nameMsg = 'errors';
                echo json_encode([
                    $this->nameSuccess => $this->success,
                    $this->nameMsg     => $this->msg,
                ]);
                exit;
            }

            $values = $this->getAttributesRequest();

            if (! isset($values['voucher']) || trim($values['voucher']) === '') {
                $this->success = false;
                $this->msg     = Yii::t('zii', 'Voucher inexistente or already used');
                $this->nameMsg = 'errors';
                echo json_encode([
                    $this->nameSuccess => $this->success,
                    $this->nameMsg     => $this->msg,
                ]);
                exit;
            }

            $modelVoucher = $this->redeemVoucherAtomically(
                $values['voucher'],
                $idUser
            );

            if (isset($modelVoucher->id)) {
                $this->success = true;
                $this->msg     = $this->msgSuccess;
            } else {
                $this->success = false;
                $this->msg     = Yii::t('zii', 'Voucher inexistente or already used');
                $this->nameMsg = 'errors';
            }

            # retorna o resultado da execucao
            echo json_encode([
                $this->nameSuccess => $this->success,
                $this->nameMsg     => $this->msg,
            ]);
        } else {

            $this->checkActionAccess([], $this->instanceModel->getModule(), 'canCreate');

            $values = $this->getAttributesRequest();
            for ($i = 0; $i < $values['quantity']; $i++) {

                $voucher                    = $this->geraVoucher();
                $modelVoucher               = new Voucher();
                $modelVoucher->id_plan      = $values['id_plan'];
                $modelVoucher->voucher      = $voucher;
                $modelVoucher->credit       = $values['credit'];
                $modelVoucher->tag          = $values['tag'];
                $modelVoucher->language     = $values['language'];
                $modelVoucher->prefix_local = $values['prefix_local'];
                try {
                    $modelVoucher->save();
                } catch (Exception $e) {
                    print_r($e);
                }
            }

            $newRecord = $this->abstractModel->findAll([
                'select' => $this->select,
                'join'   => $this->join,
                'order'  => 'id DESC',
                'limit'  => 1,
            ]);

            echo json_encode([
                $this->nameSuccess => true,
                $this->nameRoot    => $this->getAttributesModels($newRecord, $this->extraValues),
                $this->nameMsg     => $this->msgSuccess,
            ]);
            exit;

        }
    }

    /**
     * Limita as tentativas de resgate por conta cliente: maximo de 10
     * tentativas por janela de 60 segundos, por usuario, via sessao.
     *
     * @param int $idUser
     * @return bool true se dentro do limite.
     */
    protected function checkVoucherRateLimit($idUser)
    {
        $maxAttempts = 10;
        $window      = 60;
        $key         = 'voucher_redemption_attempts_' . $idUser;

        $data = Yii::app()->session[$key];
        if (! is_array($data) || ! isset($data['count'], $data['start'])) {
            $data = ['count' => 0, 'start' => time()];
        }

        if (time() - $data['start'] >= $window) {
            $data = ['count' => 0, 'start' => time()];
        }

        $data['count']++;
        Yii::app()->session[$key] = $data;

        return $data['count'] <= $maxAttempts;
    }

    protected function redeemVoucherAtomically($voucher, $idUser)
    {
        $transaction = Yii::app()->db->beginTransaction();

        try {
            $usedAt = date('Y-m-d H:i:s');
            $sql    = 'UPDATE pkg_voucher SET id_user = :idUser, used = 1, usedate = :usedAt '
                . 'WHERE id_user IS NULL AND voucher = :voucher AND used = 0 '
                . "AND usedate = '0000-00-00 00:00:00' "
                . "AND (expirationdate IS NULL OR expirationdate = '0000-00-00 00:00:00' OR expirationdate >= :now)";
            $command = Yii::app()->db->createCommand($sql);
            $command->bindValue(':idUser', (int) $idUser, PDO::PARAM_INT);
            $command->bindValue(':usedAt', $usedAt, PDO::PARAM_STR);
            $command->bindValue(':voucher', $voucher, PDO::PARAM_STR);
            $command->bindValue(':now', $usedAt, PDO::PARAM_STR);

            if ($command->execute() !== 1) {
                $transaction->rollBack();
                return null;
            }

            $modelVoucher = $this->abstractModel->find(
                'voucher = :voucher AND id_user = :idUser AND used = 1 AND usedate = :usedAt',
                [
                    ':voucher' => $voucher,
                    ':idUser'  => (int) $idUser,
                    ':usedAt'  => $usedAt,
                ]
            );

            if (! isset($modelVoucher->id)) {
                throw new RuntimeException('Claimed voucher could not be loaded');
            }

            UserCreditManager::releaseUserCredit(
                (int) $idUser,
                $modelVoucher->credit,
                'Voucher ' . $voucher
            );

            $transaction->commit();
            return $modelVoucher;
        } catch (Exception $e) {
            if ($transaction->active) {
                $transaction->rollBack();
            }
            Yii::log('Voucher redemption failed: ' . $e->getMessage(), 'error');
            return null;
        }
    }

    public function extraFilterCustom($filter)
    {
        if (isset($this->defaultFilterAgent)) {
            if (Yii::app()->session['user_type'] == 1) {
                $filter .= ' AND ' . $this->defaultFilterAgent . ' = :dfby0';
                $this->paramsFilter[':dfby0'] = 1;
            } else if (Yii::app()->session['user_type'] == 2) {
                $filter .= ' AND ' . $this->defaultFilterAgent . ' = :dfby';
                $this->paramsFilter[':dfby'] = Yii::app()->session['id_user'];
            }
        }

        if (Yii::app()->session['user_type'] == 3) {
            $filter .= ' AND t.id_user = :dfby';

            $this->paramsFilter[':dfby'] = Yii::app()->session['id_user'];
        }

        return $filter;
    }

    public function geraVoucher()
    {
        $existsVoucher = true;
        while ($existsVoucher) {
            $randVoucher = Util::generateVoucherCode();
            $sql         = "SELECT count(id) FROM pkg_voucher
                WHERE BINARY voucher = :randVoucher
                OR (SELECT count(id) FROM pkg_user WHERE BINARY callingcard_pin = :randVoucher) > 0";
            $command = Yii::app()->db->createCommand($sql);
            $command->bindValue(":randVoucher", $randVoucher, PDO::PARAM_STR);
            $countVoucher = (int) $command->queryScalar();

            if ($countVoucher === 0) {
                $existsVoucher = false;
                break;
            }
        }

        return $randVoucher;
    }
}
