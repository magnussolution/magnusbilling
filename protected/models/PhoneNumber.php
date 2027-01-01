<?php
/**
 * Modelo para a tabela "PhoneNumber".
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author Adilson Leffa Magnus.
 * @copyright Copyright (C) 2005 - 2023 MagnusSolution. All rights reserved.
 * ###################################
 *
 * This software is released under the terms of the GNU Lesser General Public License v3
 * A copy of which is available from http://www.gnu.org/copyleft/lesser.html
 *
 * Please submit bug reports, patches, etc to https://github.com/magnusbilling/mbilling/issues
 * =======================================
 * Magnusbilling.com <info@magnusbilling.com>
 * 28/10/2012
 */

class PhoneNumber extends Model
{
    protected $_module = 'phonenumber';
    /**
     * Retorna a classe estatica da model.
     * @return Prefix classe estatica da model.
     */
    public static function model($className = __CLASS__)
    {
        return parent::model($className);
    }

    /**
     * @return nome da tabela.
     */
    public function tableName()
    {
        return 'pkg_phonenumber';
    }

    /**
     * @return nome da(s) chave(s) primaria(s).
     */
    public function primaryKey()
    {
        return 'id';
    }

    /**
     * @return array validacao dos campos da model.
     */
    public function rules()
    {
        $rules = [
            ['id_phonebook, status, try', 'numerical', 'integerOnly' => true],
            ['name, city', 'length', 'max' => 40],
            ['number', 'length', 'max' => 30],
            ['info, doc, email', 'length', 'max' => 200],
        ];
        return $this->getExtraField($rules);
    }

    /**
     * @return array regras de relacionamento.
     */
    public function relations()
    {
        return [
            'idPhonebook' => [self::BELONGS_TO, 'PhoneBook', 'id_phonebook'],
        ];
    }

    public function beforeSave()
    {
        if ($this->status == 1) {
            $this->try = 0;
        }

        return parent::beforeSave();
    }

    public function reprocess($condition, $phonebookCondition, $params)
    {
        $sql = "UPDATE pkg_phonenumber AS t SET status = 1, try = 0
            WHERE t.status = 2 AND ($condition) AND EXISTS (
                SELECT 1 FROM pkg_phonebook idPhonebook
                WHERE idPhonebook.id = t.id_phonebook AND ($phonebookCondition)
            )";
        Yii::app()->db->createCommand($sql)->execute($params);
    }
}
