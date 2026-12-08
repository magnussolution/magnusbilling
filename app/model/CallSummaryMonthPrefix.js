Ext.define('MBilling.model.CallSummaryMonthPrefix', {
    extend: 'Ext.data.Model',
    fields: [{
        name: 'id',
        type: 'int'
    }, {
        name: 'month',
        type: 'date',
        dateFormat: 'Y-m'
    }, {
        name: 'id_prefix',
        type: 'int'
    }, {
        name: 'sessiontime',
        type: 'float'
    }, {
        name: 'aloc_all_calls',
        type: 'int'
    }, {
        name: 'nbcall',
        type: 'int'
    }, {
        name: 'nbcall_fail',
        type: 'int'
    }, {
        name: 'buycost',
        type: 'float'
    }, {
        name: 'sessionbill',
        type: 'float'
    }, {
        name: 'lucro',
        type: 'float'
    }, {
        name: 'markup',
        type: 'float'
    }, {
        name: 'asr',
        type: 'float'
    }, 'idPrefixprefix', 'idPrefixdestination', 'sumsessiontime', 'sumbuycost',
        'sumlucro', 'summarkup', 'sumsessionbill', 'sumnbcall', 'sumnbcallfail'],
    proxy: {
        type: 'uxproxy',
        module: 'callSummaryMonthPrefix'
    }
});
