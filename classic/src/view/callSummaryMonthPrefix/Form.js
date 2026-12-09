Ext.define('MBilling.view.callSummaryMonthPrefix.Form', {
    extend: 'Ext.ux.form.Panel',
    alias: 'widget.callsummarymonthprefixform',
    labelWidthFields: 150,
    defaultType: 'displayfield',
    initComponent: function() {
        var me = this;
        me.allowUpdate = false;
        me.allowCreate = false;
        me.items = [{
            name: 'sumsessiontime',
            fieldLabel: t('Duration'),
            renderer: function(value) {
                return Math.floor(Number(value) || 0);
            }
        }, {
            name: 'sumsessionbill',
            fieldLabel: t('Sell price'),
            renderer: Helper.Util.formatMoneyDecimal,
            hidden: App.user.hidden_prices == 1
        }, {
            name: 'sumbuycost',
            fieldLabel: t('Buy price'),
            renderer: Helper.Util.formatMoneyDecimal,
            hidden: App.user.hidden_prices == 1
        }, {
            name: 'sumlucro',
            fieldLabel: t('Gross profit'),
            renderer: Helper.Util.formatMoneyDecimal,
            hidden: App.user.hidden_prices == 1
        }, {
            name: 'summarkup',
            fieldLabel: t('Markup %'),
            renderer: Helper.Util.formatPorcente,
            hidden: App.user.hidden_prices == 1
        }, {
            name: 'sumnbcall',
            fieldLabel: t('Answered calls')
        }, {
            name: 'sumnbcallfail',
            fieldLabel: t('Failed calls')
        }];
        me.callParent(arguments);
    }
});
