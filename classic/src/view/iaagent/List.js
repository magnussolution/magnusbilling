/** Grid for the AI agent registry. */
Ext.define('MBilling.view.iaagent.List', {
    extend: 'Ext.ux.grid.Panel',
    alias: 'widget.iaagentlist',
    store: 'Iaagent',
    fieldSearch: 'name',
    initComponent: function () {
        var me = this;
        me.columns = [{
            header: t('ID'),
            dataIndex: 'id',
            flex: 1,
            hidden: true,
            hideable: App.user.isAdmin
        }, {
            header: t('Name'),
            dataIndex: 'name',
            flex: 3
        }, {
            header: t('Username'),
            dataIndex: 'idUserusername',
            filter: {
                type: 'string',
                field: 'idUser.username'
            },
            flex: 3,
            hidden: App.user.isClient,
            hideable: !App.user.isClient
        }, {
            header: t('Model'),
            dataIndex: 'model',
            flex: 3
        }, {
            header: t('Language'),
            dataIndex: 'language',
            flex: 2
        }, {
            header: t('Voice'),
            dataIndex: 'voice',
            flex: 2
        }, {
            header: t('Backend URL'),
            dataIndex: 'backend_url',
            flex: 5,
            hidden: window.isTablet
        }, {
            header: t('Share OpenAI credentials with backend'),
            dataIndex: 'share_openai_credentials',
            renderer: Helper.Util.formatBooleanActive,
            comboRelated: 'booleancombo',
            flex: 3,
            hidden: !App.user.isAdmin || window.isTablet
        }, {
            header: t('Record call'),
            dataIndex: 'record_call',
            renderer: Helper.Util.formatBooleanActive,
            comboRelated: 'booleancombo',
            flex: 2
        }, {
            header: t('Status'),
            dataIndex: 'activated',
            renderer: Helper.Util.formatBooleanActive,
            comboRelated: 'booleancombo',
            flex: 2,
            filter: {
                type: 'list',
                options: [
                    [1, t('Active')],
                    [0, t('Inactive')]
                ]
            }
        }];
        me.callParent(arguments);
    }
});
