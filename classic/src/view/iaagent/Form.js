/** Form for creating and editing agent metadata. Secrets stay in the server config. */
Ext.define('MBilling.view.iaagent.Form', {
    extend: 'Ext.ux.form.Panel',
    alias: 'widget.iaagentform',
    fieldsHideUpdateLot: ['id_user'],
    initComponent: function () {
        var me = this;
        me.items = [{
            xtype: 'userlookup',
            name: 'id_user',
            fieldLabel: t('Username'),
            ownerForm: me,
            hidden: App.user.isClient,
            allowBlank: App.user.isClient
        }, {
            name: 'name',
            fieldLabel: t('Name')
        }, {
            xtype: 'combobox',
            name: 'model',
            fieldLabel: t('Model'),
            forceSelection: true,
            editable: false,
            value: 'gpt-realtime-2.1-mini',
            store: [
                ['gpt-realtime', 'gpt-realtime'],
                ['gpt-realtime-2.1-mini', 'gpt-realtime-2.1-mini'],
                ['gpt-live-1.1', 'gpt-live-1.1']
            ]
        }, {
            name: 'language',
            fieldLabel: t('Language'),
            value: 'pt-BR'
        }, {
            name: 'voice',
            fieldLabel: t('Voice'),
            value: 'marin'
        }, {
            xtype: 'textfield',
            name: 'backend_url',
            fieldLabel: t('Backend URL'),
            allowBlank: false
        }, {
            xtype: 'booleancombo',
            name: 'share_openai_credentials',
            fieldLabel: t('Share OpenAI credentials with backend'),
            hidden: !App.user.isAdmin,
            value: 0
        }, {
            xtype: 'booleancombo',
            name: 'record_call',
            fieldLabel: t('Record call'),
            value: 0
        }, {
            xtype: 'booleancombo',
            name: 'activated',
            fieldLabel: t('Status'),
            value: 1
        }];
        me.callParent(arguments);
    }
});
