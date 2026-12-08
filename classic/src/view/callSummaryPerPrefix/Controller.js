Ext.define('MBilling.view.callSummaryPerPrefix.Controller', {
    extend: 'Ext.ux.app.ViewController',
    alias: 'controller.callsummaryperprefix',
    onEdit: function() {
        var me = this,
            item = me.store.getData().items[0];
        if (!item) {
            return;
        }
        me.sumData = item.getData();
        me.formPanel.getForm().getFields().each(function(field) {
            field.setValue(me.sumData[field.name]);
        });
        me.formPanel.expand();
    }
});
