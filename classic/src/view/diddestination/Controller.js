/**
 * Classe que define a lista de "CallShopCdr"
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
 * 01/10/2013
 */
Ext.define('MBilling.view.diddestination.Controller', {
    extend: 'Ext.ux.app.ViewController',
    alias: 'controller.diddestination',
    init: function () {
        var me = this;
        me.control({
            'didtypecombo': {
                select: me.onSelectMethod
            }
        });
        me.callParent(arguments);
    },
    onSelectMethod: function (combo, records) {
        this.showFieldsRelated(records.getData().showFields);
    },
    showFieldsRelated: function (showFields) {
        var me = this,
            fields = me.formPanel.getForm().getFields();
        fields.each(function (field) {
            if (me.formPanel.idRecord && (field.name == 'id_user' || field.name == 'id_did')) {
                field.setVisible(false);
            } else {
                field.setVisible(showFields.indexOf(field.name) !== -1);
            }
        });
    },
    onEdit: function () {
        var me = this,
            record = me.list.getSelectionModel().getSelection()[0],
            typeCombo = me.formPanel.down('didtypecombo'),
            type = record ? record.get('voip_call') : 1,
            typeRecord = typeCombo.store.findRecord('id', String(type));
        me.showFieldsRelated(typeRecord ? typeRecord.get('showFields') : ['voip_call', 'id_did', 'id_user', 'activated']);
        me.callParent(arguments);
    },
    onNew: function () {
        var me = this,
            typeCombo = me.formPanel.down('didtypecombo'),
            typeRecord = typeCombo.store.findRecord('id', '1');
        me.showFieldsRelated(typeRecord ? typeRecord.get('showFields') : ['voip_call', 'id_sip', 'id_did', 'id_user', 'activated', 'priority']);
        me.callParent(arguments);
    }
});
