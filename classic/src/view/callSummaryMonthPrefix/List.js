Ext.define('MBilling.view.callSummaryMonthPrefix.List', {
    extend: 'Ext.ux.grid.Panel',
    alias: 'widget.callsummarymonthprefixlist',
    store: 'CallSummaryMonthPrefix',
    initComponent: function() {
        var me = this;
        me.fieldSearch = 'idPrefix.prefix';
        me.buttonImportCsv = false;
        me.buttonUpdateLot = false;
        me.allowCreate = false;
        me.allowUpdate = false;
        me.allowDelete = false;
        me.columns = [{
            header: t('Month'),
            renderer: Ext.util.Format.dateRenderer('m/Y'),
            dataIndex: 'month',
            filter: {
                type: 'date',
                field: 'month',
                dateFormat: 'Ym'
            },
            flex: 3
        }, {
            header: t('Prefix'),
            dataIndex: 'idPrefixprefix',
            filter: {
                type: 'string',
                field: 'idPrefix.prefix'
            },
            flex: 2
        }, {
            header: t('Destination'),
            dataIndex: 'idPrefixdestination',
            filter: {
                type: 'string',
                field: 'idPrefix.destination'
            },
            flex: 4
        }, {
            header: t('Duration') + '/Min',
            dataIndex: 'sessiontime',
            renderer: function(value) {
                return Math.floor(Number(value) || 0);
            },
            flex: 2
        }, {
            header: t('ALOC all calls'),
            dataIndex: 'aloc_all_calls',
            renderer: Helper.Util.formatsecondsToTime,
            flex: 3
        }, {
            header: t('Answered'),
            dataIndex: 'nbcall',
            flex: 2
        }, {
            header: t('Failed'),
            dataIndex: 'nbcall_fail',
            flex: 2
        }, {
            header: t('Buy price'),
            dataIndex: 'buycost',
            renderer: Helper.Util.formatMoneyDecimal,
            flex: 3,
            hidden: App.user.hidden_prices == 1
        }, {
            header: t('Sell price'),
            dataIndex: 'sessionbill',
            renderer: Helper.Util.formatMoneyDecimal,
            flex: 3,
            hidden: App.user.hidden_prices == 1
        }, {
            header: t('Gross profit'),
            dataIndex: 'lucro',
            renderer: Helper.Util.formatMoneyDecimal,
            flex: 3,
            hidden: App.user.hidden_prices == 1
        }, {
            header: t('Markup %'),
            dataIndex: 'markup',
            renderer: Helper.Util.formatPorcente,
            flex: 3,
            hidden: App.user.hidden_prices == 1
        }, {
            header: t('ASR'),
            dataIndex: 'asr',
            renderer: Helper.Util.formatPorcente,
            flex: 2
        }];
        me.callParent(arguments);
    }
});
