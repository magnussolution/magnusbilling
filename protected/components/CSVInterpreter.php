<?php

/**
 *
 */
class CSVInterpreter
{
    private $filename;
    private $errors = [];
    private $delimiter;
    private $enclosure;
    private $escape;
    private $columns;
    private $lineTerminator = '\\r\\n';

    public function __construct($filename, $delimiter = ",", $enclosure = "\"", $escape = "/")
    {
        if (file_exists($filename)) {
            $handle = fopen($filename, 'r');
            if (($line1 = fgets($handle)) !== false) {
                // Files saved by Excel/LibreOffice often start with a UTF-8 BOM
                $line1 = preg_replace('/^\xEF\xBB\xBF/', '', $line1);
                // CRLF (Windows) or LF (Linux/macOS) line endings
                $this->lineTerminator = substr($line1, -2) === "\r\n" ? '\\r\\n' : '\\n';
                $line1 = trim($line1);
                // Excel in many locales saves CSV with ";" instead of ","
                if ($delimiter === ',' && strpos($line1, ',') === false && strpos($line1, ';') !== false) {
                    $delimiter = ';';
                }
                // Header names may be quoted, e.g. a file exported by MagnusBilling itself
                $this->columns = array_map(function ($column) use ($enclosure) {
                    return trim(trim($column), $enclosure);
                }, explode($delimiter, $line1));
            } else {
                $this->addError('The file cannot be read');
            }
            fclose($handle);

        } else {
            $this->addError('File not found');
        }

        $this->filename  = $filename;
        $this->delimiter = $delimiter;
        $this->enclosure = $enclosure;
        $this->escape    = $escape;
    }

    public function toArray()
    {
        $result = $this->getResultArray();

        return (count($this->errors) <= 0) ? $result : false;
    }

    private function getResultArray()
    {

        return ['columns' => $this->columns,
            'filename'        => $this->filename,
            'boundaries'      => [
                'delimiter' => $this->delimiter,
                'enclosure' => $this->enclosure,
                'escape'    => $this->escape,
                'lineTerminator' => $this->lineTerminator,
            ],
        ];
    }

    private function addError($description)
    {
        $this->errors[] = $description;
    }

    public function getErrors()
    {
        return $this->errors;
    }

}
