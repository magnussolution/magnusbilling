<?php

/**
 * Acoes do modulo "Methodpay".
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
 * 04/07/2012
 */

class MethodpayController extends Controller
{
    public $attributeOrder = 'id';
    public $extraValues    = ['idUser' => 'username'];

    public $fieldsFkReport = [
        'id_user' => [
            'table'       => 'pkg_user',
            'pk'          => 'id',
            'fieldReport' => 'username',
        ],
    ];

    private const PUBLIC_FIELDS = [
        'id', 'id_user', 'payment_method', 'show_name', 'country', 'active',
        'active_agent', 'fee', 'min', 'max', 'showFields', 'idUserusername',
    ];

    public $fieldsInvisibleClient = [
        'pagseguro_TOKEN',
        'P2P_CustomerSiteID',
        'P2P_KeyID',
        'P2P_Passphrase',
        'P2P_RecipientKeyID',
        'P2P_tax_amount',
        'client_id',
        'client_secret',
        'stripe_webhook_secret',
        'proxypay_key',
        'notification_email',
        'SLAppToken',
        'SLAccessToken',
        'SLSecret',
        'SLIdProduto',
        'SLvalidationtoken',

    ];
    public $fieldsInvisibleAgent = [
        'id_group',
    ];

    public function init()
    {
        $this->instanceModel = new Methodpay;
        $this->abstractModel = Methodpay::model();
        $this->titleReport   = Yii::t('zii', 'Payment Methods');
        parent::init();
    }

    public function actionRead2()
    {

        $values = explode(":", $this->config['global']['purchase_amount']);

        $amount = [];

        foreach ($values as $key => $value) {

            array_push(
                $amount,
                [
                    'id'     => $key + 1,
                    'amount' => $value
                ]
            );
        }

        echo json_encode([
            $this->nameRoot  => $amount,
            $this->nameCount => 10,
            $this->nameSum   => [],
        ]);
    }

    public function extraFilterCustom($filter)
    {
        if (Yii::app()->session['user_type'] > 1 && $this->filterByUser) {
            if (Yii::app()->session['isAgent']) {
                $filter .= ' AND t.id_user = :dfbyb AND active = :dfbyb';
                $this->paramsFilter[':dfbyb'] = 1;
            } else if (Yii::app()->session['isClient']) {
                $filter .= ' AND t.id_user = :dfbya AND active = :dfbyb';
                $this->paramsFilter[':dfbya'] = Yii::app()->session['id_agent'];
                $this->paramsFilter[':dfbyb'] = 1;
            }
        }
        return $filter;
    }

    public function createCondition($filter)
    {
        if (!Yii::app()->session['isAdmin'] && is_array($filter)) {
            foreach ($filter as $item) {
                if (isset($item->type) && !$this->isPublicField($item->field ?? null)) {
                    $this->sendError('Invalid request parameters. Check the submitted values.', [], 400);
                }
            }
        }
        return parent::createCondition($filter);
    }

    public function setSort()
    {
        parent::setSort();
        if (!Yii::app()->session['isAdmin'] && $this->sort !== null && $this->sort !== '') {
            foreach (explode(',', (string) $this->sort) as $sort) {
                $field = preg_split('/\s+/', trim($sort), 2)[0];
                if (!$this->isPublicField($field)) {
                    $this->sendError('Invalid sorting parameters.', [], 400);
                }
            }
        }
    }

    public function getColumnsFromReport($columns, $fieldGroup = null, $type = 'csv')
    {
        if (!Yii::app()->session['isAdmin']) {
            foreach ($columns as $column) {
                if (!$this->isPublicField($column['dataIndex'] ?? null)) {
                    $this->sendError('Invalid request parameters. Check the submitted values.', [], 400);
                }
            }
            if ($fieldGroup !== null && $fieldGroup !== '' && !$this->isPublicField($fieldGroup)) {
                $this->sendError('Invalid request parameters. Check the submitted values.', [], 400);
            }
        }
        return parent::getColumnsFromReport($columns, $fieldGroup, $type);
    }

    private function isPublicField($field)
    {
        if (!is_string($field)) {
            return false;
        }
        if ($field === 'idUser.username') {
            return true;
        }
        return in_array(preg_replace('/^t\./', '', $field), self::PUBLIC_FIELDS, true);
    }

    public function setAttributesModels($attributes, $models)
    {
        $session = Yii::app()->session;
        foreach ($attributes as $key => $attribute) {
            $ownsMethod = $session['isAgent'] && (int) $session['id_user'] > 0
                && (int) $attribute['id_user'] === (int) $session['id_user'];
            if (!$session['isAdmin'] && !$ownsMethod) {
                $attributes[$key] = array_intersect_key($attribute, array_flip(self::PUBLIC_FIELDS));
            }
            if (strtolower((string) $attribute['payment_method']) !== 'paghiper') {
                continue;
            }

            $showFields = array_filter(explode(',', (string) $attribute['showFields']));
            if (!in_array('client_id', $showFields, true)) {
                $showFields[] = 'client_id';
            }
            $attributes[$key]['showFields'] = implode(',', $showFields);
        }

        return $attributes;
    }
}
