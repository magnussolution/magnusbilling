<?php

/**
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author Adilson Leffa Magnus.
 * @copyright Copyright (C) 2005 - 2021 MagnusSolution. All rights reserved.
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

class AuthenticateAgi
{
    public static function authenticateUser($agi, $MAGNUS)
    {
        $agi->verboseEvent('Authentication', 'AUTH_STARTED', 'Authenticating the call owner.', 4, [
            'account' => $MAGNUS->accountcode,
        ]);
        $authentication = false;

        /* TRY WITH THE CALLERID AUTHENTICATION*/
        $authentication = AuthenticateAgi::callerIdAuthenticate($MAGNUS, $agi, $authentication);

        //AUTHENTICATION VIA TECHPREFIX
        $authentication = AuthenticateAgi::techPrefixAuthenticate($MAGNUS, $agi, $authentication);

        if (! $MAGNUS->techPrefixAuthenticationRejected) {
            /*TRY WITH THE ACCOUNTCODE AUTHENTICATION*/
            $authentication = AuthenticateAgi::accountcodeAuthenticate($MAGNUS, $agi, $authentication);

            /*TRY WITH THE SIPPROXY AUTHENTICATION*/
            $authentication = AuthenticateAgi::sipProxyAuthenticate($MAGNUS, $agi, $authentication);

            /* AUTHENTICATE BY PIN */
            $authentication = AuthenticateAgi::callingCardAuthenticate($MAGNUS, $agi, $authentication);

            $authentication = AuthenticateAgi::checkIfCallShopCall($MAGNUS, $agi, $authentication);
        }

        if ($authentication == false || $MAGNUS->active == 0 || $MAGNUS->active == 2) {
            $agi->verboseEvent('Authentication', 'AUTH_FAILED', 'Call authentication failed or the user account is inactive.', 1, [
                'account' => $MAGNUS->accountcode,
                'userStatus' => isset($MAGNUS->active) ? $MAGNUS->active : '',
            ]);
            $prompt = "prepaid-auth-fail";
            //force the audio to play
            $MAGNUS->play_audio = true;
        } else {
            $agi->verboseEvent('Authentication', 'AUTH_SUCCESS', 'Call owner authenticated successfully.', 3, [
                'username' => $MAGNUS->username,
                'sipAccount' => $MAGNUS->sip_account,
                'plan' => $MAGNUS->id_plan,
            ]);
            $prompt = $MAGNUS->check_expirationdate_customer($agi);
        }

        if (strlen($prompt) > 0) {
            $MAGNUS->executePlayAudio($prompt, $agi);
            $MAGNUS->hangup($agi);
        }

        AuthenticateAgi::checkUserCallLimit($MAGNUS, $agi);

        AuthenticateAgi::checkPlanTechPrefix($MAGNUS, $agi);

        AuthenticateAgi::checkPlanIntraInter($MAGNUS, $agi);

        AuthenticateAgi::checkIfIsAgent($MAGNUS, $agi);

        if (isset($agi->username)) {
            $agi->username = $MAGNUS->username;
        }

        $agi->set_variable('CHANNEL(language)', $MAGNUS->language);

        return $authentication;
    }

    public static function callerIdAuthenticate(&$MAGNUS, &$agi, $authentication)
    {
        if ($authentication == false && $MAGNUS->agiconfig['cid_enable'] == 1 && is_numeric($MAGNUS->CallerID) && $MAGNUS->CallerID > 0) {
            $agi->verbose('Try callerID authentication ' . $MAGNUS->CallerID, 15);
            $sql = "SELECT * FROM pkg_callerid WHERE cid = '$MAGNUS->CallerID' AND activated = 1 LIMIT 1";
            $agi->verbose($sql, 25);
            $modelCallerid = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

            if (isset($modelCallerid->id)) {
                $sql = "SELECT *, u.id id, u.id_user id_user FROM pkg_user u INNER JOIN pkg_plan p ON u.id_plan = p.id WHERE u.id = '$modelCallerid->id_user' LIMIT 1";
                $agi->verbose($sql, 25);
                $modelUser = $agi->query($sql)->fetch(PDO::FETCH_OBJ);
                $sql       = "SELECT * FROM pkg_sip  WHERE id_user = '$modelUser->id' LIMIT 1";
                $agi->verbose($sql, 25);
                $modelSip = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

                $MAGNUS->sip_account = $modelSip->name;

                AuthenticateAgi::setMagnusAttrubutes($MAGNUS, $agi, $modelUser, $modelSip, 'callerid');

                $agi->verboseEvent('Authentication', 'AUTH_BY_CALLERID', 'Authenticated using an authorized CallerID.', 3, [
                    'callerid' => $MAGNUS->CallerID,
                    'username' => $MAGNUS->username,
                ]);
                $authentication = true;
            }
        }
        return $authentication;
    }

    public static function techPrefixAuthenticate(&$MAGNUS, &$agi, $authentication)
    {
        $tech = substr($MAGNUS->dnid, 0, $MAGNUS->config['global']['ip_tech_length']);
        $sql  = "SELECT * FROM pkg_sip WHERE techprefix = '$tech' AND host != 'dynamic' LIMIT 1";
        $agi->verbose($sql, 25);
        $modelSip = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

        if ($authentication != true && isset($modelSip->id)) {

            if ($agi->debugMode) {
                $from = $modelSip->host;
            } else {
                $remoteAddress = $agi->get_variable('CHANNEL(pjsip,remote_addr)', true);
                if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $remoteAddress, $matches)) {
                    // IPv6: [2001:db8::1]:5060
                    $from = $matches[1];
                } elseif (preg_match('/^([^:]+)(?::\d+)?$/', $remoteAddress, $matches)) {
                    // IPv4: 192.168.10.20:5060
                    $from = $matches[1];
                }
            }
            $agi->verbose('Try accountcode + techprefix authentication tech=' . $tech . ' SIPhost=' . $modelSip->host . ' from=' . $from, 15);

            if ($modelSip->host == $from) {

                $sql = "SELECT *, u.id id, u.id_user id_user FROM pkg_user u INNER JOIN pkg_plan p ON u.id_plan = p.id WHERE u.id =  $modelSip->id_user LIMIT 1";
                $agi->verbose($sql, 25);
                $modelUser = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

                AuthenticateAgi::setMagnusAttrubutes($MAGNUS, $agi, $modelUser, $modelSip, 'siptech');
                $MAGNUS->sip_account = $modelSip->name;
                $MAGNUS->dnid        = substr($MAGNUS->dnid, $MAGNUS->config['global']['ip_tech_length']);
                $agi->verboseEvent('Authentication', 'AUTH_BY_TECHPREFIX', 'Authenticated using the SIP user tech prefix.', 3, [
                    'techPrefix' => $tech,
                    'username' => $MAGNUS->username,
                    'destination' => $MAGNUS->dnid,
                ]);
                $authentication = true;
            }
        }

        return $authentication;
    }

    public static function accountcodeAuthenticate(&$MAGNUS, &$agi, $authentication)
    {
        if (strlen($MAGNUS->accountcode) >= 1 && $authentication != true) {
            $agi->verbose('Try accountcode authentication ' . $MAGNUS->accountcode, 15);
            $sql = "SELECT *, u.id id, u.id_user id_user FROM pkg_user u INNER JOIN pkg_plan p ON u.id_plan = p.id WHERE username = '$MAGNUS->accountcode'  LIMIT 1";
            $agi->verbose($sql, 25);
            $modelUser = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

            if (isset($modelUser->id)) {
                AuthenticateAgi::setMagnusAttrubutes($MAGNUS, $agi, $modelUser, [], 'accountcode');
                $agi->verboseEvent('Authentication', 'AUTH_BY_ACCOUNTCODE', 'Authenticated using the account code.', 3, [
                    'username' => $MAGNUS->username,
                ]);
                $authentication = true;
            }
        }
        return $authentication;
    }

    public static function sipProxyAuthenticate(&$MAGNUS, &$agi, $authentication)
    {
        if ($authentication != true && filter_var($agi->get_variable("X_AUTH_IP", true), FILTER_VALIDATE_IP) !== false) {
            $agi->verbose("TRY Authentication via Proxy ");

            $remoteAddress = $agi->get_variable(
                'CHANNEL(pjsip,remote_addr)',
                true
            );

            $proxyServer = $remoteAddress;
            if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $remoteAddress, $matches)) {
                $proxyServer = $matches[1];
            } elseif (preg_match('/^([^:]+)(?::\d+)?$/', $remoteAddress, $matches)) {
                $proxyServer = $matches[1];
            }

            if (filter_var($proxyServer, FILTER_VALIDATE_IP) === false) {
                return $authentication;
            }

            $sql = "SELECT id FROM pkg_servers WHERE host = ? LIMIT 1";
            $agi->verbose($sql, 25);
            $statement = $agi->prepare($sql);
            $statement->execute([$proxyServer]);
            $modelServers = $statement->fetch(PDO::FETCH_OBJ);

            if (isset($modelServers->id)) {
                $accountcode = $agi->get_variable("P-Accountcode", true);
                if ($accountcode === '<null>') {
                    $clientIp = $agi->get_variable("X-AUTH-IP", true);
                    if (filter_var($clientIp, FILTER_VALIDATE_IP) === false) {
                        return $authentication;
                    }

                    $sql = "SELECT * FROM pkg_sip WHERE host = ? LIMIT 1";
                    $agi->verbose($sql, 25);
                    $statement = $agi->prepare($sql);
                    $statement->execute([$clientIp]);
                    $modelSip = $statement->fetch(PDO::FETCH_OBJ);

                    if (isset($modelSip->id)) {
                        $sql = "SELECT *, u.id id, u.id_user id_user FROM pkg_user u INNER JOIN pkg_plan p ON u.id_plan = p.id WHERE u.id = ? LIMIT 1";
                        $agi->verbose($sql, 25);
                        $statement = $agi->prepare($sql);
                        $statement->execute([$modelSip->id_user]);
                        $modelUser = $statement->fetch(PDO::FETCH_OBJ);
                        if (! isset($modelUser->id)) {
                            return $authentication;
                        }

                        AuthenticateAgi::setMagnusAttrubutes($MAGNUS, $agi, $modelUser, $modelSip, 'sipproxy');
                        $authentication = true;
                        $agi->verbose("AUTHENTICATION BY X-AUTH-IP header (" . $clientIp . "), accountcode" . $MAGNUS->accountcode);
                    }
                } else {
                    $MAGNUS->setAccountcode($agi, $accountcode);
                    $sql = "SELECT *, u.id id, u.id_user id_user FROM pkg_user u INNER JOIN pkg_plan p ON u.id_plan = p.id WHERE u.username = ? LIMIT 1";
                    $agi->verbose($sql, 25);
                    $statement = $agi->prepare($sql);
                    $statement->execute([$MAGNUS->accountcode]);
                    $modelUser = $statement->fetch(PDO::FETCH_OBJ);
                    if (isset($modelUser->id)) {
                        AuthenticateAgi::setMagnusAttrubutes($MAGNUS, $agi, $modelUser, [], 'sipproxy');
                        $authentication = true;
                        $agi->verbose("AUTHENTICATION BY P-Accountcode header " . $MAGNUS->accountcode);
                    }
                }
            } else {
                $agi->verbose("Try send call with X-AUTH-IP, BUT IS INVALID ", $proxyServer, 1);
            }
        }
        return $authentication;
    }

    public static function pinAuthenticate(&$MAGNUS, &$agi, $authentication, $pin)
    {

        $agi->verbose('Try pin authentication ' . $pin, 15);
        $sql = "SELECT *, u.id id, u.id_user id_user FROM pkg_user u INNER JOIN pkg_plan p ON u.id_plan = p.id WHERE callingcard_pin = '$pin' LIMIT 1";
        $agi->verbose($sql, 25);
        $modelUser = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

        if (isset($modelUser->id)) {
            AuthenticateAgi::setMagnusAttrubutes($MAGNUS, $agi, $modelUser, [], 'pin');
            $agi->verbose("AUTHENTICATION BY PIN:" . $pin, 6);
            $authentication = true;
        }

        return $authentication;
    }

    public static function voucherAuthenticate(&$MAGNUS, &$agi, $authentication, $pin)
    {
        $agi->verbose("Check voucher Number $pin");
        //check if the PIN is a valid voucher
        $sql = "SELECT * FROM pkg_voucher WHERE voucher = '$pin' AND used = 0 LIMIT 1";
        $agi->verbose($sql, 25);
        $modelVoucher = $agi->query($sql)->fetch(PDO::FETCH_OBJ);
        if (isset($modelVoucher->id)) {
            $agi->verbose("Found valid voucher Number $pin");
            $fields = "id_user, username, id_group, id_plan, password, credit,
                        active, callingcard_pin, callshop, plan_day, boleto_day, language, prefix_local";

            $user = $MAGNUS->getNewUsername($agi);
            $pass = $MAGNUS->generatePassword(8, true, true, true, false);

            $values = "1,'" . $user . "', 3,'" . $modelVoucher->id_plan . "',
                    '" . $pass . "', '" . $modelVoucher->credit . "',
                    1, '" . $modelVoucher->voucher . "', 0, 0,0, '" . $modelVoucher->language . "',
                    '" . $modelVoucher->prefix_local . "'";

            $sql = "INSERT INTO pkg_user ($fields) VALUES ($values)";
            $agi->verbose($sql, 25);
            $agi->exec($sql);
            $MAGNUS->id_user = $agi->lastInsertId();

            //Marca o voucher como usado
            $sql = "UPDATE pkg_voucher SET id_user = $MAGNUS->id_user, usedate = NOW(), used = 1 WHERE voucher = '$pin' LIMIT 1";
            $agi->verbose($sql, 25);
            $agi->exec($sql);

            $values = "" . $MAGNUS->id_user . ",'" . $modelVoucher->credit . "','Voucher " . $modelVoucher->voucher . ". Old credit " . $modelUser->credit . "',1";
            $sql    = "INSERT INTO pkg_refill (id_user,credit,description,payment) VALUES ($values)";
            $agi->verbose($sql, 25);
            $agi->exec($sql);

            $sql = "SELECT *, u.id id, u.id_user id_user FROM pkg_user u INNER JOIN pkg_plan p ON u.id_plan = p.id WHERE u.id = $MAGNUS->id_user LIMIT 1";
            $agi->verbose($sql, 25);
            $modelUser = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

            AuthenticateAgi::setMagnusAttrubutes($MAGNUS, $agi, $modelUser, [], 'voucher');
            $authentication = true;
        }
        return $authentication;
    }

    public static function callingCardAuthenticate(&$MAGNUS, &$agi, $authentication)
    {
        if ($authentication != true) {
            $agi->verbose('try callingcard', 6);

            if ($MAGNUS->config['global']['enable_callingcard'] == 1) {

                for ($retries = 0; $retries < 3; $retries++) {
                    $agi->answer();

                    if (($retries > 0) && (strlen($prompt) > 0)) {
                        $agi->verbose($prompt, 3);
                        $agi->stream_file($prompt, '#');
                    }
                    if ($res < 0) {
                        $res = -1;
                        break;
                    }

                    $res      = 0;
                    $res_dtmf = $agi->get_data('prepaid-enter-pin-number', 6000, 6);

                    $agi->verbose('PIN callingcard ' . $res_dtmf["result"], 20);

                    $pin = $res_dtmf["result"];

                    if (! isset($pin) || strlen($pin) == 0) {
                        $prompt = "prepaid-no-card-entered";
                        $agi->verbose('No user entered', 6);
                        continue;
                    }

                    if (strlen($pin) > 6 || strlen($pin) < 6) {
                        $agi->verbose($prompt, 6);
                        $prompt = "prepaid-invalid-digits";
                        continue;
                    }

                    $authentication = AuthenticateAgi::pinAuthenticate($MAGNUS, $agi, $authentication, $pin);

                    if ($authentication == true) {
                        break;
                    } else {

                        $authentication = AuthenticateAgi::voucherAuthenticate($MAGNUS, $agi, $authentication, $pin);

                        if ($authentication == true) {
                            break;
                        } else {
                            $prompt = "prepaid-auth-fail";
                            continue;
                        }
                    }
                }
            } else {
                $MAGNUS->hangup($agi);
            }
        }
        return $authentication;
    }

    public static function checkPlanIntraInter(&$MAGNUS, $agi)
    {
        if ($MAGNUS->config['global']['intra-inter'] == '1') {
            $agi->verbose(substr($MAGNUS->modelSip->callerid, 0, 4) . "  " . substr($MAGNUS->dnid, 0, 4), 30);

            //if user callerId is equal the fist 4 digits of dialnumber, it is a intra call
            if (substr($MAGNUS->modelSip->callerid, 0, 4) == substr($MAGNUS->dnid, 0, 4)) {
                $sql = "SELECT name FROM pkg_plan WHERE id = " . $MAGNUS->id_plan . "  LIMIT 1";
                $agi->verbose($sql, 25);
                $modelPlan = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

                $sql = "SELECT * FROM pkg_plan WHERE name = '" . $modelPlan->name . " Intra'  LIMIT 1";
                $agi->verbose($sql, 25);
                $modelPlan = $agi->query($sql)->fetch(PDO::FETCH_OBJ);
                if (isset($modelPlan->id)) {
                    //if found plan with Intra in the name, change the plan
                    $agi->verbose("INTRA PLAN FOUND AND CHANGED \$MAGNUS->id_plan to " . $modelPlan->name, 5);
                    $MAGNUS->id_plan = $modelPlan->id;
                }
            }
        }
    }

    public static function checkIfIsAgent(&$MAGNUS, $agi)
    {
        /*check if user is a agent user*/
        if (! is_null($MAGNUS->id_agent) && $MAGNUS->id_agent > 1) {
            $MAGNUS->id_plan_agent = $MAGNUS->id_plan;
            $sql                   = "SELECT * FROM pkg_user WHERE id =" . $MAGNUS->id_agent . " LIMIT 1";
            $agi->verbose($sql, 25);
            $MAGNUS->modelUserAgent = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

            $MAGNUS->id_plan       = $MAGNUS->modelUserAgent->id_plan;
            $MAGNUS->agentUsername = $MAGNUS->modelUserAgent->username;

            $agi->verbose("Reseller id_Plan $MAGNUS->id_plan_agent, user id_plan $MAGNUS->id_plan", 6);
        }
    }

    public static function checkPlanTechPrefix(&$MAGNUS, &$agi)
    {
        if (strlen($MAGNUS->dnid) > 13) {
            //tech prefix to route
            $sql = "SELECT id,portabilidadeFixed,portabilidadeMobile FROM pkg_plan WHERE techprefix = '" . substr($MAGNUS->dnid, 0, 5) . "'  LIMIT 1";
            $agi->verbose($sql, 25);
            $modelPlan = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

            if (isset($modelPlan->id)) {
                $planTechPrefix        = substr($MAGNUS->dnid, 0, 5);
                $MAGNUS->id_plan       = $modelPlan->id;
                $MAGNUS->dnid          = substr($MAGNUS->dnid, 5);
                $MAGNUS->planTechPrefix = $planTechPrefix;
                $agi->verbose("Changed plan via TechPrefix: Plan used $MAGNUS->id_plan - Number: $MAGNUS->dnid ", 15);
                $agi->verboseEvent('Rate', 'PLAN_BY_TECHPREFIX', 'The rate plan was selected using the plan tech prefix.', 3, [
                    'techPrefix' => $planTechPrefix,
                    'plan' => $MAGNUS->id_plan,
                    'destination' => $MAGNUS->dnid,
                ]);
                $MAGNUS->portabilidadeMobile = $modelPlan->portabilidadeMobile;
                $MAGNUS->portabilidadeFixed  = $modelPlan->portabilidadeFixed;
            }
        }
    }

    public static function checkUserCallLimit(&$MAGNUS, &$agi)
    {
        if ($MAGNUS->user_calllimit == 0) {
            $agi->verbose("Send Congestion user call limit", 3);

            if ($MAGNUS->modelUser->calllimit_error == 403) {
                $agi->execute('busy', 'busy');
            } else {
                $agi->execute('congestion', 'Congestion');
            }

            $MAGNUS->hangup($agi);
        } elseif ($MAGNUS->mode == 'standard' && ($MAGNUS->user_calllimit >= 0 || $MAGNUS->modelSip->calllimit > 0)) {
            //check user call limit
            $agi->verbose('check user call limit', 5);

            $asmanager = new AGI_AsteriskManager();
            $asmanager->connect('localhost', 'magnus', 'magnussolution');

            $channelsData = $asmanager->command("core show channels concise");
            $channelsData = explode("\n", $channelsData["data"]);
            $asmanager->disconnect();
            $sql = "SELECT name FROM pkg_sip WHERE accountcode = '" . $MAGNUS->username . "'";
            $agi->verbose($sql, 25);
            $modelSip    = $agi->query($sql)->fetchAll(PDO::FETCH_OBJ);
            $sipAccounts = '';
            foreach ($modelSip as $key => $sip) {
                $sipAccounts .= $sip->name . '|';
            }

            $sipAccounts = substr($sipAccounts, 0, -1);
            $calls       = $callsSIP = 0;
            foreach ($channelsData as $key => $line) {
                if (preg_match("/^PJSIP\/($sipAccounts)-.*(Ring|Up)/", $line) && ! preg_match("/Outgoing Line/", $line)) {
                    $calls++;
                }
                if (preg_match("/^PJSIP\/($MAGNUS->sip_account)-.*(Ring|Up)/", $line) && ! preg_match("/Outgoing Line/", $line)) {
                    $callsSIP++;
                }
            }


            if (
                ($MAGNUS->user_calllimit > 0 && $calls > $MAGNUS->user_calllimit)
                || ($MAGNUS->modelSip->calllimit > 0 && $callsSIP > $MAGNUS->modelSip->calllimit)
            ) {
                $agi->verbose("Send Congestion user call limit", 3);

                if ($MAGNUS->modelUser->calllimit_error == 403) {
                    $agi->execute('busy', 'busy');
                } else {
                    $agi->execute('congestion', 'Congestion');
                }

                $MAGNUS->hangup($agi);
            }
        }
    }

    public static function checkIfCallShopCall(&$MAGNUS, &$agi, $authentication)
    {
        //verfica se é cliente de callshop, e se a cabina esta ativa
        if ($MAGNUS->callshop == 1) {
            $sql = "SELECT * FROM pkg_sip WHERE name = '$MAGNUS->sip_account'  LIMIT 1";
            $agi->verbose($sql, 25);
            $modelSip = $agi->query($sql)->fetch(PDO::FETCH_OBJ);

            if (isset($modelSip->status) && $modelSip->status == 0) {
                $agi->verbose("CABINA DISABLED " . $MAGNUS->sip_account, 3);
                $authentication = false;
            }
        }

        return $authentication;
    }

    public static function setMagnusAttrubutes(&$MAGNUS, &$agi, $model, $modelSip, $type)
    {

        if (! isset($model->removeinterprefix)) {
            $sql = "SELECT removeinterprefix, play_audio, portabilidadeMobile, portabilidadeFixed, tariff_limit  FROM pkg_plan WHERE id = " . $model->id_plan . " LIMIT 1";
            $agi->verbose($sql, 25);
            $modelPlan                  = $agi->query($sql)->fetch(PDO::FETCH_OBJ);
            $model->removeinterprefix   = $modelPlan->removeinterprefix;
            $model->portabilidadeMobile = $modelPlan->portabilidadeMobile;
            $model->portabilidadeFixed  = $modelPlan->portabilidadeFixed;
            $model->play_audio          = $modelPlan->play_audio;
            $model->tariff_limit        = $modelPlan->tariff_limit;
        }

        $MAGNUS->modelUser           = $model;
        $MAGNUS->credit              = $model->credit;
        $MAGNUS->id_plan             = $model->id_plan;
        $MAGNUS->active              = $model->active;
        $MAGNUS->typepaid            = $model->typepaid;
        $MAGNUS->creditlimit         = $model->creditlimit;
        $MAGNUS->language            = $model->language;
        $MAGNUS->setAccountcode($agi, $model->username);
        $MAGNUS->username            = $model->username;
        $MAGNUS->removeinterprefix   = $model->removeinterprefix;
        $MAGNUS->portabilidadeMobile = $model->portabilidadeMobile;
        $MAGNUS->portabilidadeFixed  = $model->portabilidadeFixed;
        $MAGNUS->tariff_limit        = $model->tariff_limit;
        $MAGNUS->play_audio          = $model->play_audio;
        $MAGNUS->redial              = $model->redial;
        $MAGNUS->enableexpire        = $model->enableexpire;
        $MAGNUS->expirationdate      = $model->expirationdate;
        $MAGNUS->expiredays          = $model->expiredays;
        $MAGNUS->creationdate        = $model->creationdate;
        $MAGNUS->id_user             = $model->id;
        $MAGNUS->id_agent            = $model->id_user;
        $MAGNUS->restriction         = $model->restriction;
        $MAGNUS->restriction_use     = $model->restriction_use;
        $MAGNUS->callshop            = $model->callshop;
        $MAGNUS->id_offer            = $model->id_offer;
        $MAGNUS->prefix_local        = $model->prefix_local;
        $MAGNUS->countryCode         = $model->country;
        $MAGNUS->user_calllimit      = $model->calllimit;
        $MAGNUS->mix_monitor_format  = $model->mix_monitor_format;
        $MAGNUS->credit              = $MAGNUS->typepaid == 1
            ? $MAGNUS->credit + $MAGNUS->creditlimit
            : $MAGNUS->credit;

        if (! isset($modelSip->id)) {
            $sql = "SELECT * FROM pkg_sip WHERE name = ? LIMIT 1";
            $agi->verbose($sql, 25);
            $statement = $agi->prepare($sql);
            $statement->execute([$MAGNUS->sip_account]);
            $MAGNUS->modelSip = $statement->fetch(PDO::FETCH_OBJ);
        } else {
            $MAGNUS->modelSip = $modelSip;
        }


        if ($MAGNUS->modelSip->techprefix > 0 && $type != 'siptech') {
            $agi->verboseEvent('Authentication', 'AUTH_TECHPREFIX_REQUIRED', 'The SIP account requires its tech prefix.', 1, [
                'sipAccount' => $MAGNUS->sip_account,
                'destination' => $MAGNUS->dnid,
            ]);
            $agi->execute('congestion', 'Congestion');
            $MAGNUS->hangup($agi);
        }

        $MAGNUS->sip_id_trunk_group = $MAGNUS->modelSip->id_trunk_group;

        if ($MAGNUS->voicemail != 1) {
            $MAGNUS->voicemail = isset($MAGNUS->modelSip->id) ? $MAGNUS->modelSip->voicemail : false;
        }
        if ($MAGNUS->record_call == 0) {
            $MAGNUS->record_call = (isset($MAGNUS->modelSip->id) && $MAGNUS->modelSip->record_call) || $MAGNUS->agiconfig['record_call'] ? true : false;
        }
    }
}
