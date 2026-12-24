<?php
/**
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author Adilson Leffa Magnus.
 * @copyright Copyright (C) 2005 - 2023 MagnusSolution. All rights reserved.
 * ###################################
 *
 * This software is released under the terms of the GNU Lesser General Public License v2.1
 * A copy of which is available from http://www.gnu.org/copyleft/lesser.html
 *
 * Please submit bug reports, patches, etc to https://github.com/magnusbilling/mbilling/issues
 * =======================================
 * Magnusbilling.com <info@magnusbilling.com>
 *
 */
class ApiAccess
{
    public function checkAuthentication($baseController)
    {

        $config = $baseController->config;

        $modelApi = Api::model()->find('api_key = :key AND status = 1', [
            ':key' => $_SERVER['HTTP_KEY'],
        ]);

        if ( ! isset($modelApi->id)) {
            exit('invalid API access');
        }
        $api_key         = $modelApi->api_key;
        $api_secret      = $modelApi->api_secret;
        $ips_restriction = trim($modelApi->api_restriction_ips);

        $req = $_POST;

        $req['nonce'] = $_POST['nonce'];

        $post_data = http_build_query($req, '', '&');
        $sign      = hash_hmac('sha512', $post_data, $api_secret);

        if ($_SERVER['HTTP_SIGN'] === $sign && $_SERVER['HTTP_KEY'] == $api_key) {

            if (strlen($ips_restriction)) {
                $allowed = false;
                $ips     = explode(',', $ips_restriction);

                foreach ($ips as $ip) {

                    if ($_SERVER['REMOTE_ADDR'] == $ip) {
                        $allowed = true;
                        break;
                    }
                }

                if ($allowed === false) {
                    exit('invalid IP');
                }

            }

            $modelUser = $modelApi->idUser;
            if (isset($modelUser->id)) {

                $this->checkPermissions($modelApi, $baseController);

                if (isset($_POST['createUser'])) {
                    $this->createUser($baseController, $modelUser);
                    exit;
                }

                // Keep the API identity request-local, including on early exits.
                Yii::app()->session->close();
                Yii::app()->session->clear();

                $_GET['page']  = isset($_POST['page']) ? $_POST['page'] : 1;
                $_GET['start'] = isset($_POST['start']) ? $_POST['start'] : 0;
                $_GET['limit'] = isset($_POST['limit']) ? $_POST['limit'] : 25;

                $_GET['filter'] = isset($_POST['filter']) ? $_POST['filter'] : '';

                $idUserType                          = $modelUser->idGroup->idUserType->id;
                Yii::app()->session['isAdmin']       = $idUserType == 1 ? true : false;
                Yii::app()->session['isAgent']       = $idUserType == 2 ? true : false;
                Yii::app()->session['isClient']      = $idUserType == 3 ? true : false;
                Yii::app()->session['isClientAgent'] = isset($modelUser->id_user) && $modelUser->id_user > 1 ? true : false;
                Yii::app()->session['id_plan']       = $modelUser->id_plan;
                Yii::app()->session['credit']        = isset($modelUser->credit) ? $modelUser->idUser->credit : 0;
                Yii::app()->session['username']      = $modelUser->username;
                Yii::app()->session['logged']        = true;
                Yii::app()->session['id_user']       = $modelUser->id;
                Yii::app()->session['id_agent']      = is_null($modelUser->id_user) ? 1 : $modelUser->id_user;
                Yii::app()->session['name_user']     = $modelUser->firstname . ' ' . $modelUser->lastname;
                Yii::app()->session['id_group']      = $modelUser->id_group;
                Yii::app()->session['user_type']     = $idUserType;
                Yii::app()->session['language']      = $modelUser->language;
                Yii::app()->session['currency']      = $config['global']['base_currency'];

                Yii::app()->session['adminLimitUsers'] = $idUserType == 1 && GroupUserGroup::model()->exists(
                    'id_group_user = :group', [':group' => $modelUser->id_group]
                );
                $modelGroupModule             = GroupModule::model()->getGroupModule(Yii::app()->session['id_group'], Yii::app()->session['isClient'], Yii::app()->session['id_user']);
                Yii::app()->session['action'] = $baseController->getActions($modelGroupModule);

                if (isset($_POST['getMenu']) && isset($_POST['username'])) {

                    $modelUser = User::model()->find('username = :key', [':key' => $_POST['username']]);

                    if (isset($modelUser->id)) {

                        $modelGroupModule = GroupModule::model()->getGroupModule($modelUser->id_group, $idUserType == 3 ? true : false, $modelUser->id);
                        echo json_encode([
                            'menu'    => $baseController->getMenu($modelGroupModule),
                            'actions' => $baseController->getActions($modelGroupModule),
                        ]);
                    } else {
                        echo 'not found user';
                    }
                    exit;
                }

                if (isset($_POST['getFields'])) {
                    if ( ! AccessManager::getInstance($_POST['module'])->canRead()) {
                        header('HTTP/1.0 401 Unauthorized');
                        die("Access denied in module:" . $_POST['module']);
                    }
                    $module = $_POST['module'];
                    $rules  = $module::model()->rules();

                    echo json_encode($rules);
                    exit;

                } else if (isset($_POST['getModules'])) {

                    $dir         = '/var/www/html/mbilling/protected/controllers/';
                    $controllers = [];
                    foreach (scandir($dir) as $file) {
                        $controllers[strtolower(preg_replace('/Controller\.php/', '', $file))] = lcfirst(preg_replace('/Controller\.php/', '', $file));
                    }

                    $modelGroupModule = GroupModule::model()->findAll('id_group = :key', [':key' => Yii::app()->session['id_group']]);
                    $modules          = [];
                    foreach ($modelGroupModule as $values) {
                        if ($values->idModule->module != "") {

                            if (isset($controllers[$values->idModule->module])) {
                                $modules[] = ['Menu name' => substr($values->idModule->text, 3, -2), 'Module name' => $controllers[$values->idModule->module]];
                            }

                        }
                    }
                    exit(json_encode($modules));
                }

                return true;
            } else {
                exit('invalid user');
            }
        } else {
            exit('invalid API access');
        }

    }

    private function checkPermissions($modelApi, $controller)
    {
        // Shortcuts terminate in checkAuthentication and never dispatch a Yii action.
        if (isset($_POST['createUser'])) {
            $required = 'c';
        } elseif (isset($_POST['getFields']) || isset($_POST['getModules'])
            || (isset($_POST['getMenu']) && isset($_POST['username']))) {
            $required = 'r';
        } else {
            $action = $_POST['action'] ?? null;
            if (! is_string($action) || $action === '' || isset($_POST['getMenu'])
                || strcasecmp($action, (string) $controller->actionName) !== 0) {
                exit('invalid API action');
            }

            $permissions = [
                'read'                 => 'r',
                'destroy'              => 'd',
                'buy'                  => 'u',
                'liberar'              => 'u',
                'getNewUsername'       => 'r',
                'getNewPassword'       => 'r',
                'getNewPinCallingcard'  => 'r',
                'resendActivationEmail' => 'u',
                'spyCall'              => 'd',
            ];
            $required = $action === 'save'
                ? $this->savePermission($controller)
                : ($permissions[$action] ?? null);
        }

        if ($required === null || strpos((string) $modelApi->action, $required) === false) {
            exit('invalid API action');
        }
    }

    private function savePermission($controller)
    {
        // Use the same payload as BaseController::actionSave, including JSON rows.
        $values = $_POST;
        if (array_key_exists($controller->nameRoot, $_POST)) {
            $rows = $_POST[$controller->nameRoot];
            if (! is_string($rows) || isset($_POST['id'])) {
                return null;
            }
            $values = json_decode($rows, true);
            if (! is_array($values) || ! $values || array_key_exists(0, $values)) {
                return null;
            }
        }

        $id = array_key_exists('id', $values) ? $values['id'] : 0;
        if ((! is_string($id) && ! is_int($id)) || ! preg_match('/\A(?:0|[1-9][0-9]*)\z/', (string) $id)) {
            return null;
        }
        if (isset($_POST['filter']) && $_POST['filter'] !== '') {
            exit('You only can edit one data per time');
        }
        return (string) $id === '0' ? 'c' : 'u';
    }

    private function createUser($baseController, $owner)
    {
        // This shortcut runs before the API session is populated.
        $type = (int) ($owner->idGroup->id_user_type ?? 0);
        if ((int) $owner->active !== 1 || ! in_array($type, [1, 2], true)) {
            return $baseController->sendError('Access denied.', [], 403);
        }
        $modules = GroupModule::model()->getGroupModule($owner->id_group, false, $owner->id);
        $actions = $baseController->getActions($modules);
        if (strpos($actions['user'] ?? '', 'c') === false) {
            return $baseController->sendError('Access denied.', [], 403);
        }

        $allowed = [
            'username', 'password', 'callingcard_pin', 'firstname', 'lastname',
            'email', 'email2', 'phone', 'mobile', 'address', 'neighborhood',
            'city', 'state', 'country', 'zipcode', 'language', 'doc', 'vat',
            'company_name', 'commercial_name', 'company_website', 'description',
        ];
        $values = array_intersect_key($_POST, array_flip($allowed));
        foreach ($values as $value) {
            if (! is_scalar($value)) {
                return $baseController->sendError('Invalid request parameters. Check the submitted values.', [], 400);
            }
        }

        $isAgent = $type === 2;
        $values['id_user'] = $isAgent ? (int) $owner->id : 1;
        $condition = 't.id_user_type = 3';
        $params = [];
        if ($isAgent) {
            $condition .= ' AND t.id = :group';
            $params[':group'] = (int) $owner->id_group_agent;
        } elseif (GroupUserGroup::model()->exists('id_group_user = :admin', [':admin' => $owner->id_group])) {
            $condition .= ' AND t.id IN (SELECT id_group FROM pkg_group_user_group WHERE id_group_user = :admin)';
            $params[':admin'] = $owner->id_group;
        }
        $group = GroupUser::model()->find($condition, $params);
        if (! isset($group->id)) {
            return $baseController->sendError('Access denied.', [], 403);
        }
        $values['id_group'] = $group->id;

        $condition = 'id_user = :owner';
        $params = [':owner' => $values['id_user']];
        if (isset($_POST['id_plan'])) {
            if (! is_scalar($_POST['id_plan']) || ! preg_match('/\A[1-9][0-9]*\z/', (string) $_POST['id_plan'])) {
                return $baseController->sendError('Invalid request parameters. Check the submitted values.', [], 400);
            }
            $condition .= ' AND id = :plan';
            $params[':plan'] = $_POST['id_plan'];
        } else {
            $condition .= ' AND signup = 1';
        }
        $plan = Plan::model()->find($condition, $params);
        if (! isset($plan->id)) {
            return $baseController->sendError('Invalid request parameters. Check the submitted values.', [], 400);
        }
        $values['id_plan'] = $plan->id;
        // Agent-controlled plans must not bypass the refill limits.
        $values['credit'] = ! $isAgent && ! isset($_POST['id_plan']) ? ($plan->ini_credit ?? 0) : 0;

        if ($baseController->config['global']['api_allow_same_ip'] == 0 && isset($values['email'])) {
            $modelUser = User::model()->find('email = :key', [':key' => $values['email']]);

            if (isset($modelUser->id)) {

                echo json_encode([
                    'success' => false,
                    'errors'  => 'This email already in use',
                ]);

                exit;

            }
        }

        if (isset($values['username'])) {
            $modelUser = User::model()->find('username = :key', [':key' => $values['username']]);

            if (isset($modelUser->id)) {
                echo json_encode([
                    'success' => false,
                    'errors'  => 'This username already in use',
                ]);
                exit;
            }
        }

        $values['username']        = isset($values['username']) ? $values['username'] : Util::getNewUsername();
        $values['password']        = isset($values['password']) ? $values['password'] : trim(Util::generatePassword(10, true, true, true, false));
        $values['callingcard_pin'] = isset($values['callingcard_pin']) ? $values['callingcard_pin'] : Util::getNewLock_pin();
        $modelUser             = new User();
        $modelUser->attributes = $values;
        $success               = $modelUser->save();

        if ($success) {

            $modelSip              = new Sip();
            $modelSip->id_user     = $modelUser->id;
            $modelSip->name        = $modelUser->username;
            $modelSip->allow       = 'g729,gsm,alaw,ulaw';
            $modelSip->host        = 'dynamic';
            $modelSip->insecure    = 'no';
            $modelSip->defaultuser = $modelUser->username;
            $modelSip->secret      = $modelUser->password;
            if (strlen($modelUser->phone) > 5) {
                $modelSip->callerid   = $modelUser->phone;
                $modelSip->cid_number = $modelUser->phone;
            }
            $modelSip->save();

            AsteriskAccess::instance()->generateSipPeers();

            $attributes = [];
            foreach ($modelUser as $key => $item) {
                if ($item !== null && $item !== '' && (! $isAgent || ! in_array($key, [
                    'id_group', 'enableexpire', 'expirationdate', 'loginkey',
                ], true))) {
                    $attributes[$key] = $item;
                }
            }

            echo json_encode([
                'success' => true,
                'data'    => $attributes,
            ]);

        } else {
            echo json_encode([
                'success' => false,
                'errors'  => $modelUser->getErrors(),
            ]);
        }

    }
}
