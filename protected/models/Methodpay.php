<?php
/**
 * Modelo para a tabela "Methodpay".
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author Adilson Leffa Magnus.
 * @copyright Copyright (C) 2005 - 2023 MagnusSolution. All rights reserved.
 * ###################################
 *
 * This software is released under the terms of the GNU Lesser General Public License v3
 * A copy of which is available from http://www.gnu.org/copyleft/lesser.html
 *
 * Please submit bug reports, patches, etc to https://github.com/magnusbilling/mbilling/issues
 * =======================================
 * Magnusbilling.com <info@magnusbilling.com>
 * 19/09/2012
 */

class Methodpay extends Model
{
    protected $_module = 'methodpay';
    /**
     * Retorna a classe estatica da model.
     *
     * @return GroupUserActionSubModule classe estatica da model.
     */
    public static function model($className = __CLASS__)
    {
        return parent::model($className);
    }

    /**
     *
     *
     * @return nome da tabela.
     */
    public function tableName()
    {
        return 'pkg_method_pay';
    }

    /**
     *
     *
     * @return nome da(s) chave(s) primaria(s).
     */
    public function primaryKey()
    {
        return 'id';
    }

    /**
     *
     *
     * @return array validacao dos campos da model.
     */
    public function rules()
    {
        $rules = [
            ['id, payment_method, country', 'required'],
            ['active, id_user, SLIdProduto,min,max', 'numerical', 'integerOnly' => true],
            ['proxypay_key', 'filter', 'filter' => [$this, 'normalizeProxypayKey']],
            ['proxypay_entity', 'filter', 'filter' => [$this, 'normalizeProxypayEntity']],
            ['notification_email', 'filter', 'filter' => 'trim'],
            ['notification_email', 'length', 'max' => 254],
            ['notification_email', 'email'],
            ['fee', 'filter', 'filter' => [$this, 'normalizeFee']],
            ['proxypay_key, proxypay_entity, proxypay_hours, proxypay_sandbox, fee', 'validateProxypay'],
            ['fee', 'numerical', 'min' => 0, 'max' => 100],
            ['fee', 'match', 'pattern' => '/^\d{1,3}(?:\.\d{1,2})?$/D'],
            ['obs, client_id, client_secret, stripe_webhook_secret', 'length', 'max' => 500],
            ['P2P_tax_amount', 'length', 'max' => 10],
            ['P2P_CustomerSiteID, P2P_KeyID, P2P_Passphrase, P2P_RecipientKeyID', 'length', 'max' => 100],
            ['pagseguro_TOKEN,url, show_name, SLvalidationtoken', 'length', 'max' => 100],
            ['SLAppToken,SLAccessToken,SLSecret', 'length', 'max' => 50],
            ['username', 'length', 'max' => 1000],
        ];
        return $this->getExtraField($rules);
    }

    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), [
            'notification_email' => Yii::t('zii', 'Payment notification email'),
        ]);
    }

    public function normalizeProxypayKey($value)
    {
        if (!is_string($value)) {
            return $value;
        }
        // The HTTP client adds the authorization scheme itself.
        return preg_replace('/^(?:Authorization:[ \t]*)?Token[ \t]+/i', '', trim($value, " \t\r\n"));
    }

    public function normalizeProxypayEntity($value)
    {
        return is_string($value) ? trim($value) : $value;
    }

    public function validateProxypay($attribute, $params)
    {
        if ($this->payment_method !== 'proxypay') {
            return;
        }
        $value = $this->$attribute;
        if (!$this->active && ($value === null || $value === '') &&
            in_array($attribute, ['proxypay_key', 'proxypay_entity'], true)) {
            return;
        }
        switch ($attribute) {
            case 'proxypay_key':
                if (!is_string($value) || !preg_match('/^[!-~]{1,500}$/D', $value)) {
                    $this->addError($attribute, Yii::t('zii', 'Enter the ProxyPay API key without spaces or line breaks.'));
                }
                break;
            case 'proxypay_entity':
                if (!is_scalar($value) || !preg_match('/^[0-9]{1,5}$/D', (string) $value) || (int) $value === 0) {
                    $this->addError($attribute, Yii::t('zii', 'Enter the Multicaixa entity code (1 to 5 digits, greater than zero).'));
                }
                break;
            case 'proxypay_hours':
                if (!is_scalar($value) || !ctype_digit((string) $value) || $value < 1 || $value > 8760) {
                    $this->addError($attribute, Yii::t('zii', 'Set the reference validity to 1–8760 hours.'));
                }
                break;
            case 'proxypay_sandbox':
                if (!is_scalar($value) || !in_array((string) $value, ['0', '1'], true)) {
                    $this->addError($attribute, Yii::t('zii', 'Enable or disable test mode.'));
                }
                break;
            case 'fee':
                if (!is_numeric($value) || $value < 0 || $value >= 100) {
                    $this->addError($attribute, Yii::t('zii', 'The ProxyPay fee must be between 0% and 99.99%.'));
                }
                break;
        }
    }

    public function normalizeFee($value)
    {
        return is_string($value) ? str_replace(',', '.', trim($value)) : $value;
    }

    /**
     *
     *
     * @return array regras de relacionamento.
     */
    public function relations()
    {
        return [
            'idUser' => [self::BELONGS_TO, 'User', 'id_user'],
        ];
    }
}
