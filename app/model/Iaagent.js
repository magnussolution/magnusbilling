/** ExtJS model for the AI agent registry. */
Ext.define('MBilling.model.Iaagent', {
    extend: 'Ext.data.Model',
    fields: [{
        name: 'id',
        type: 'int'
    }, {
        name: 'id_user',
        type: 'int'
    }, {
        name: 'name',
        type: 'string'
    }, {
        name: 'model',
        type: 'string'
    }, {
        name: 'language',
        type: 'string'
    }, {
        name: 'voice',
        type: 'string'
    }, {
        name: 'activated',
        type: 'int'
    }, {
        name: 'record_call',
        type: 'int'
    }, {
        name: 'backend_url',
        type: 'string'
    }, 'idUserusername'],
    proxy: {
        type: 'uxproxy',
        module: 'iaagent'
    }
});
