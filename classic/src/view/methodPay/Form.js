/**
 * Classe que define o form de "Admin"
 *
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author Adilson Leffa Magnus.
 * @copyright Copyright (C) 2005 - 2021 MagnusBilling. All rights reserved.
 * ###################################
 *
 * This software is released under the terms of the GNU Lesser General Public License v3
 * A copy of which is available from http://www.gnu.org/copyleft/lesser.html
 *
 * Please submit bug reports, patches, etc to https://github.com/magnussolution/magnusbilling7/issues
 * =======================================
 * Magnusbilling.org <info@magnussolution.com>
 * 25/06/2012
 */
Ext.define('MBilling.view.methodPay.Form', {
    extend: 'Ext.ux.form.Panel',
    alias: 'widget.methodpayform',
    initComponent: function () {
        var me = this;
        me.items = [{
            xtype: 'methodpaycombo',
            name: 'payment_method',
            valueField: 'payment_method',
            fieldLabel: t('Payment methods')
        }, {
            name: 'show_name',
            fieldLabel: t('Show name')
        }, {
            xtype: 'userlookup',
            ownerForm: me,
            name: 'id_user',
            fieldLabel: t('Username')
        }, {
            xtype: 'paymentcountrycombo',
            name: 'country',
            fieldLabel: t('Country')
        }, {
            xtype: 'booleancombo',
            name: 'active',
            fieldLabel: t('Active')
        }, {
            xtype: 'moneyfield',
            name: 'min',
            fieldLabel: t('Min amount'),
            mask: App.user.currency + ' #9.999.990,' + App.user.decimalPrecision,
            value: 10
        }, {
            xtype: 'moneyfield',
            name: 'max',
            fieldLabel: t('Max amount'),
            mask: App.user.currency + ' #9.999.990,' + App.user.decimalPrecision,
            value: 500
        }, {
            name: 'username',
            fieldLabel: t('Username'),
            allowBlank: true
        }, {
            name: 'url',
            fieldLabel: t('URL'),
            allowBlank: true
        }, {
            xtype: 'numberfield',
            name: 'fee',
            minValue: 0,
            maxValue: 100,
            decimalPrecision: 2,
            decimalSeparator: '.',
            baseChars: '0123456789,',
            allowExponential: false,
            processRawValue: function(value) {
                return Ext.form.field.Number.prototype.processRawValue.call(this, String(value).replace(',', '.'));
            },
            value: 0,
            fieldLabel: t('Fee'),
            allowBlank: false
        }, {
            name: 'pagseguro_TOKEN',
            fieldLabel: t('TOKEN'),
            allowBlank: true
        }, {
            name: 'P2P_CustomerSiteID',
            fieldLabel: t('P2P CustomerSiteID'),
            allowBlank: true
        }, {
            name: 'P2P_KeyID',
            fieldLabel: t('P2P KeyID'),
            allowBlank: true
        }, {
            name: 'P2P_Passphrase',
            fieldLabel: t('P2P Passphrase'),
            allowBlank: true
        }, {
            name: 'P2P_RecipientKeyID',
            fieldLabel: t('P2P RecipientKeyID'),
            allowBlank: true
        }, {
            name: 'P2P_tax_amount',
            fieldLabel: t('P2P Tax Amount'),
            allowBlank: true
        }, {
            name: 'client_id',
            fieldLabel: t('Client id'),
            allowBlank: true
        }, {
            name: 'client_secret',
            fieldLabel: t('Client secret'),
            allowBlank: true
        }, {
            name: 'proxypay_key',
            inputType: 'password',
            fieldLabel: t('API Key'),
            allowBlank: true
        }, {
            name: 'proxypay_entity',
            fieldLabel: t('Multicaixa entity'),
            maxLength: 5,
            maskRe: /[0-9]/,
            allowBlank: true
        }, {
            name: 'proxypay_hours',
            xtype: 'numberfield',
            fieldLabel: t('Validity (hours)'),
            allowDecimals: false,
            minValue: 1,
            maxValue: 8760,
            value: 24
        }, {
            name: 'proxypay_sandbox',
            xtype: 'booleancombo',
            fieldLabel: t('Test mode'),
            value: 1
        }, {
            name: 'notification_email',
            fieldLabel: t('Payment notification email'),
            vtype: 'email',
            allowBlank: true
        }, {
            name: 'stripe_webhook_secret',
            fieldLabel: t('Webhook signing secret'),
            inputType: 'password',
            allowBlank: true
        }];
        me.callParent(arguments);
    }
});