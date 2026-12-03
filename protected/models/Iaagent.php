<?php

/** Model for pkg_ia_agent. Secrets are kept outside the database. */
class Iaagent extends Model
{
    protected $_module = 'iaagent';

    public static function model($className = __CLASS__)
    {
        return parent::model($className);
    }

    public function tableName()
    {
        return 'pkg_ia_agent';
    }

    public function primaryKey()
    {
        return 'id';
    }

    public function rules()
    {
        return [
            ['id_user, name, model, language, voice, backend_url', 'required'],
            ['id_user, activated, record_call, share_openai_credentials', 'numerical', 'integerOnly' => true],
            ['name', 'length', 'max' => 100],
            ['model, voice', 'length', 'max' => 80],
            ['language', 'length', 'max' => 20],
            ['backend_url', 'length', 'max' => 512],
            ['model', 'in', 'range' => ['gpt-realtime', 'gpt-realtime-2.1-mini', 'gpt-live-1.1']],
            ['language', 'match', 'pattern' => '/^[a-z]{2,3}(?:-[a-zA-Z]{2,8})?$/D'],
            ['backend_url', 'validateBackend'],
        ];
    }

    public function validateBackend($attribute, $params)
    {
        $url = trim((string) $this->backend_url);
        $parts = parse_url($url);
        if (
            ! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            $this->addError('backend_url', 'Backend URL must be an HTTPS base URL.');
        }
    }

    public function relations()
    {
        return [
            'idUser' => [self::BELONGS_TO, 'User', 'id_user'],
            'didDestinations' => [self::HAS_MANY, 'Diddestination', 'id_ia_agent'],
        ];
    }
}
