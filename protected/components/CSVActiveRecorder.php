<?php

class CSVActiveRecorder
{
    private $translations;
    private $data;
    private $model;
    private $errors = [];
    private $additionalParams;

    public function __construct(array $data, $model, $additionalParams = [])
    {
        $this->translations = require __DIR__ . '/../../resources/locale/php/en/csv-translate.php';
        $this->data = $data;
        $this->model = $model;
        $this->additionalParams = $additionalParams;
    }

    public function save()
    {
        try {
            $columns = $this->translateColumns();
            $modelColumns = array_keys($this->model->getAttributes());
            if (! $columns || array_diff($columns, $modelColumns) || count(array_unique($columns)) !== count($columns)) {
                throw new InvalidArgumentException('Invalid CSV columns');
            }
            $this->data['columns'] = $columns;
            Yii::app()->db->createCommand($this->createSQL($this->model->tableName()))->execute();
            return true;
        } catch (CDbException | InvalidArgumentException $e) {
            $this->errors[] = Yii::t('zii', 'Invalid request parameters. Check the submitted values.');
            return false;
        }
    }

    private function createSQL($tableName)
    {
        $db = Yii::app()->db;
        $delimiter = $this->data['boundaries']['delimiter'];
        $lineEnding = $this->data['boundaries']['lineTerminator'] ?? '\r\n';
        if (! in_array($delimiter, [',', ';'], true) || ! in_array($lineEnding, ['\r\n', '\n'], true)) {
            throw new InvalidArgumentException('Invalid CSV boundaries');
        }

        $columns = array_keys($this->model->getAttributes());
        $fixed = [];
        foreach ($this->additionalParams as $param) {
            if (! in_array($param['key'], $columns, true) || ! is_scalar($param['value'])) {
                throw new InvalidArgumentException('Invalid CSV assignment');
            }
            $fixed[$param['key']] = $db->quoteValue((string) $param['value']);
        }

        $variables = [];
        $assignments = [];
        foreach (array_values($this->data['columns']) as $index => $column) {
            $variable = '@csv' . $index;
            $variables[] = $variable;
            if (! array_key_exists($column, $fixed)) {
                $assignments[] = $db->quoteColumnName($column) . ' = ' . $variable;
            }
        }
        foreach ($fixed as $column => $value) {
            $assignments[] = $db->quoteColumnName($column) . ' = ' . $value;
        }

        return 'LOAD DATA LOCAL INFILE ' . $db->quoteValue($this->data['filename'])
            . ' INTO TABLE ' . $db->quoteTableName($tableName)
            . ' CHARACTER SET UTF8 FIELDS TERMINATED BY ' . $db->quoteValue($delimiter)
            . " OPTIONALLY ENCLOSED BY '\"' LINES TERMINATED BY '$lineEnding' IGNORE 1 LINES"
            . ' (' . implode(', ', $variables) . ') SET ' . implode(', ', $assignments);
    }

    public function translateColumns()
    {
        $columns = [];
        $modelColumns = array_keys($this->model->getAttributes());
        foreach ($this->data['columns'] as $header) {
            $header = str_replace(' ', '_', trim($header));
            if (in_array($header, $modelColumns, true)) {
                $columns[] = $header;
                continue;
            }
            $name = $header;
            foreach ($this->translations as $column => $aliases) {
                if (in_array($header, $aliases, true)) {
                    $name = $column;
                }
            }
            $columns[] = $name;
        }
        return $columns;
    }

    public function getErrors()
    {
        return $this->errors;
    }
}
