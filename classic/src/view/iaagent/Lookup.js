/** Class to define lookup of an AI agent, following the IVR lookup pattern. */
Ext.define('MBilling.view.iaagent.Lookup', {
    extend: 'Ext.ux.form.field.Lookup',
    alias: 'widget.iaagentlookup',
    name: 'id_ia_agent',
    fieldLabel: t('AI Agent'),
    displayField: 'idIaAgentname',
    displayFieldList: 'name',
    gridConfig: {
        xtype: 'iaagentlist',
        fieldSearch: 'name',
        columns: [{
            header: t('Name'),
            dataIndex: 'name',
            flex: 5
        }, {
            header: t('Username'),
            dataIndex: 'idUserusername',
            filter: {
                type: 'string',
                field: 'idUser.username'
            },
            flex: 4
        }, {
            header: t('Model'),
            dataIndex: 'model',
            flex: 3
        }]
    }
});
