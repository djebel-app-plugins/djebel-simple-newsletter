<?php
/*
dj_plugin_name: Djebel Simple Newsletter
dj_description: Simple newsletter subscription form with double opt-in, honeypot spam protection. Supports title, CTA content, and GDPR compliance.
dj_version: 1.0.1
dj_license: GPL-2.0-or-later
*/


/**
 * Custom exception for honeypot detection - silently handled
 */
class Djebel_Plugin_Simple_Newsletter_Honeypot_Exception extends \Exception
{
    // This exception is intentionally silent - no message needed
}

$obj = Djebel_Plugin_Simple_Newsletter::getInstance();

class Djebel_Plugin_Simple_Newsletter
{
    // 8 digits: of a hundred million codes a guess finds one in tens of millions, where 4 digits
    // gave one in a few thousand
    const AUTH_CODE_LENGTH = 8;
    const AUTH_CODE_ACTION = 'newsletter_subscribe';

    // Tries at one address's code before that address is refused until the window ends
    const VERIFY_MAX_TRIES = 5;
    const VERIFY_TRIES_WINDOW = 3600;

    private $file = '';
    private $auth_salt = '';

    public function __construct()
    {
        $shortcode_obj = Dj_App_Shortcode::getInstance();
        $shortcode_obj->addShortcode('djebel-simple-newsletter', [ $this, 'renderNewsletterForm', ] );

        Dj_App_Hooks::addAction('app.core.init', [ $this, 'handleAjax', ]);
    }

    /**
     * Route AJAX requests to the appropriate handler
     * @return void
     */
    public function handleAjax()
    {
        $req_obj = Dj_App_Request::getInstance();
        $action = $req_obj->get('djebel_plugin_simple_newsletter_action');

        if (empty($action)) {
            return;
        }

        if (!$req_obj->isPost('djebel_plugin_simple_newsletter_action')) {
            return;
        }

        if ($action === 'join') {
            $this->ajaxJoin();
        } elseif ($action === 'verify') {
            $this->ajaxVerify();
        }
    }

    /**
     * AJAX handler: user submits email, generate code and send verification email
     * @return void
     */
    private function ajaxJoin()
    {
        $req_obj = Dj_App_Request::getInstance();
        $response = [
            'status' => false,
            'msg' => 'An error occurred. Please try again.',
        ];

        try {
            // Honeypot check
            $honeypot_website = $req_obj->get('djebel_plugin_simple_newsletter_website');
            $honeypot_phone = $req_obj->get('djebel_plugin_simple_newsletter_phone');

            if (!empty($honeypot_website) || !empty($honeypot_phone)) {
                throw new Djebel_Plugin_Simple_Newsletter_Honeypot_Exception();
            }

            $email = $req_obj->get('djebel_plugin_simple_newsletter_email');

            if (empty($email)) {
                throw new Dj_App_Exception('Please enter your email');
            }

            $is_valid_email = filter_var($email, FILTER_VALIDATE_EMAIL);

            if (!$is_valid_email) {
                throw new Dj_App_Exception('Invalid email');
            }

            // Server-side GDPR check (client-side required attr is not enough)
            $render_agree = $req_obj->get('djebel_plugin_simple_newsletter_gdpr_required');

            if (!empty($render_agree)) {
                $gdpr_accept = $req_obj->get('djebel_plugin_simple_newsletter_gdpr_accept');

                if (empty($gdpr_accept)) {
                    throw new Dj_App_Exception('Please accept the terms to continue');
                }
            }

            // Allow custom validation via hook
            $ctx = [];
            $ctx['data'] = [ 'email' => $email, ];
            Dj_App_Hooks::doAction('app.plugin.simple_newsletter.validate_data', $ctx);

            $auth_salt = $this->getAuthSalt();

            // Generate deterministic auth code
            $code_params = [
                'email' => $email,
                'salt' => $auth_salt,
                'action' => self::AUTH_CODE_ACTION,
                'length' => self::AUTH_CODE_LENGTH,
            ];

            $code = Dj_App_String_Util::generateAuthCode($code_params);

            // Empty when the site has no auth secret to make codes with; the log says why under this id
            if (empty($code)) {
                $req_id = Dj_App_Util::reqId();

                throw new Dj_App_Exception("A code could not be made for you right now. Please try again in a few minutes. (ref: {$req_id})");
            }

            // Save to unconfirmed list
            $unconfirmed_params = [ 'email' => $email, ];
            $save_res_obj = $this->saveUnconfirmed($unconfirmed_params);

            // The code is checked without this list, so the visitor can still subscribe
            if ($save_res_obj->isError()) {
                Dj_App_Log::error($save_res_obj->msg, __METHOD__);
            }

            // Format and send verification email, in two groups of 4: 1234 5678
            $format_params = [ 'code' => $code, 'chunk_size' => 4, ];
            $code_formatted = Dj_App_String_Util::formatAuthCode($format_params);

            $send_params = [
                'email' => $email,
                'code_formatted' => $code_formatted,
            ];

            $send_res_obj = $this->sendVerificationEmail($send_params);

            if ($send_res_obj->isError()) {
                Dj_App_Log::error($send_res_obj->msg, __METHOD__);

                // The log stamps every line with this id, so the visitor's ref leads to the reason
                $req_id = Dj_App_Util::reqId();

                throw new Dj_App_Exception("The email with your code could not be sent. Please try again in a few minutes. (ref: {$req_id})");
            }

            // Always show generic message (prevent email enumeration)
            $response['status'] = true;
            $response['msg'] = 'Check your email and enter the verification code below.';

        } catch (Djebel_Plugin_Simple_Newsletter_Honeypot_Exception $e) {
            // Fake success for bots
            $response['status'] = true;
            $response['msg'] = 'Done';

        } catch (Exception $e) {
            $response['msg'] = $e->getMessage();
        }

        $req_obj->json($response);
    }

    /**
     * AJAX handler: user submits code, verify and save to confirmed list
     * @return void
     */
    private function ajaxVerify()
    {
        $req_obj = Dj_App_Request::getInstance();
        $response = [
            'status' => false,
            'msg' => 'An error occurred. Please try again.',
        ];

        try {
            // Honeypot check
            $honeypot_website = $req_obj->get('djebel_plugin_simple_newsletter_website');
            $honeypot_phone = $req_obj->get('djebel_plugin_simple_newsletter_phone');

            if (!empty($honeypot_website) || !empty($honeypot_phone)) {
                throw new Djebel_Plugin_Simple_Newsletter_Honeypot_Exception();
            }

            $email = $req_obj->get('djebel_plugin_simple_newsletter_email');
            $code = $req_obj->get('djebel_plugin_simple_newsletter_code');

            if (empty($email) || empty($code)) {
                throw new Dj_App_Exception('Invalid or expired code. Please try again.');
            }

            // Every try at an address is counted before anything else is done with it, so guessing
            // stops after a few, and posts sent together can't slip past the count. Counted per
            // address, case aside, so one address's tries never lock out another.
            $email_key = Dj_App_String_Util::trim($email);
            $email_key = strtolower($email_key);
            $email_hash = sha1($email_key);
            $tries_key = 'verify_tries_' . $email_hash;

            $tries_params = [
                'plugin' => 'djebel-simple-newsletter',
                'ttl' => self::VERIFY_TRIES_WINDOW,
            ];

            $tries_res_obj = Dj_App_Cache::increment($tries_key, $tries_params);

            // Not counted is not checked: the limit would no longer hold
            if ($tries_res_obj->isError()) {
                $log_data = [ 'msg' => 'A code try could not be counted, so the code was not checked', 'error_detail' => $tries_res_obj->msg, ];
                Dj_App_Log::error($log_data, __METHOD__);

                $req_id = Dj_App_Util::reqId();

                throw new Dj_App_Exception("Your code could not be checked right now. Please try again in a few minutes. (ref: {$req_id})");
            }

            if ($tries_res_obj->count > self::VERIFY_MAX_TRIES) {
                $log_data = [ 'msg' => 'Too many code tries for one address; refused until the window ends', 'email_hash' => $email_hash, ];
                Dj_App_Log::warn($log_data, __METHOD__);

                $req_id = Dj_App_Util::reqId();
                $window_minutes = self::VERIFY_TRIES_WINDOW / 60;

                throw new Dj_App_Exception("Too many wrong codes were entered for this email address, so it is locked for now. Please wait {$window_minutes} minutes, then enter the code from your email. (ref: {$req_id})");
            }

            // Fire before verify action
            $ctx = [
                'email' => $email,
                'code' => $code,
            ];

            Dj_App_Hooks::doAction('app.plugin.simple_newsletter.before_verify', $ctx);

            $auth_salt = $this->getAuthSalt();

            // Empty when the site has no auth secret, so no code could pass; the log says why under this id
            if (empty($auth_salt)) {
                $req_id = Dj_App_Util::reqId();

                throw new Dj_App_Exception("Your code could not be checked right now. Please try again in a few minutes. (ref: {$req_id})");
            }

            // Verify the code
            $verify_params = [
                'email' => $email,
                'code' => $code,
                'salt' => $auth_salt,
                'action' => self::AUTH_CODE_ACTION,
                'length' => self::AUTH_CODE_LENGTH,
            ];

            $is_valid = Dj_App_String_Util::verifyAuthCode($verify_params);

            if (!$is_valid) {
                throw new Dj_App_Exception('Invalid or expired code. Please try again.');
            }

            // Code is valid - save to confirmed CSV
            $subscriber_params = [ 'email' => $email, ];
            $data = $this->buildSubscriberData($subscriber_params);

            $ctx = [ 'email' => $email, ];
            $data = Dj_App_Hooks::applyFilter('app.plugin.simple_newsletter.data', $data, $ctx);

            $file = $this->getFile();
            $res = $this->writeCsv($file, $data);

            if ($res->isError()) {
                throw new Dj_App_Exception('Failed to subscribe. Please try again later');
            }

            // Fire after verify action
            $after_ctx = [
                'email' => $email,
            ];

            Dj_App_Hooks::doAction('app.plugin.simple_newsletter.after_verify', $after_ctx);

            $response['status'] = true;
            $response['msg'] = 'Done';

        } catch (Djebel_Plugin_Simple_Newsletter_Honeypot_Exception $e) {
            // Fake success for bots
            $response['status'] = true;
            $response['msg'] = 'Done';

        } catch (Exception $e) {
            $response['msg'] = $e->getMessage();
        }

        $req_obj->json($response);
    }

    /**
     * Build subscriber data array (email, date, user agent, IP)
     * @param array $params Must contain 'email'
     * @return array
     */
    private function buildSubscriberData($params = [])
    {
        $email = empty($params['email']) ? '' : $params['email'];
        $req_obj = Dj_App_Request::getInstance();
        $ip = $req_obj->getUserIP();

        $data = [];
        $data['email'] = $email;
        $data['creation_date'] = date('r');
        $data['user_agent'] = $req_obj->getUserAgent();
        $data['ip'] = $ip;

        return $data;
    }

    /**
     * Get path to unconfirmed subscribers CSV (single rolling file)
     * @return string
     */
    public function getUnconfirmedFile()
    {
        $dir = Dj_App_Util::getCorePrivateDataDir() . '/plugins/djebel-simple-newsletter';
        $file = $dir . '/unconfirmed.csv';
        $file = Dj_App_Hooks::applyFilter('app.plugin.simple_newsletter.unconfirmed_file', $file);

        return $file;
    }

    /**
     * Save email to unconfirmed list
     * @param array $params Must contain 'email'
     * @return Dj_App_Result
     */
    public function saveUnconfirmed($params = [])
    {
        $email = empty($params['email']) ? '' : $params['email'];

        if (empty($email)) {
            $res_obj = new Dj_App_Result();
            $res_obj->msg = 'Email is required';

            return $res_obj;
        }

        $data = $this->buildSubscriberData($params);

        $file = $this->getUnconfirmedFile();
        $res_obj = $this->writeCsv($file, $data);

        return $res_obj;
    }

    /**
     * Send verification code email via djebel-mailer. Only a mailer's own success counts as sent: with
     * no mailer to answer, or one that breaks, the result is an error and its msg says why.
     * @param array $params Must contain 'email' and 'code_formatted'
     * @return Dj_App_Result msg: the reason of a failure, for the log only
     */
    public function sendVerificationEmail($params = [])
    {
        $email = empty($params['email']) ? '' : $params['email'];
        $code_formatted = empty($params['code_formatted']) ? '' : $params['code_formatted'];

        $subject = 'Your verification code';
        $body = "Your verification code is: " . $code_formatted . "\n\n";
        $body .= "This code expires in 24 hours.\n\n";
        $body .= "If you did not request this subscription, you can ignore this email.";

        // Allow customization via filter
        $email_data = [
            'subject' => $subject,
            'body' => $body,
            'email' => $email,
            'code_formatted' => $code_formatted,
        ];

        $ctx = [];
        $email_data = Dj_App_Hooks::applyFilter('app.plugin.simple_newsletter.verification_email', $email_data, $ctx);

        $mail_params = [
            'to' => $email,
            'subject' => $email_data['subject'],
            'body' => $email_data['body'],
            'is_html' => false,
        ];

        $res_obj = new Dj_App_Result();
        $res_obj->status(false);

        try {
            $mail_res_obj = Dj_App_Hooks::applyFilter('app.plugins.mailer.send_email', '', $mail_params);

            // With no mailer installed, the filter hands back the empty string it was given
            if ($mail_res_obj instanceof Dj_App_Result) {
                $res_obj = $mail_res_obj;
            } else {
                $res_obj->msg = 'No mailer answered app.plugins.mailer.send_email: is djebel-mailer installed?';
            }
        } catch (Throwable $e) {
            $res_obj->msg = $e->getMessage();
        }

        return $res_obj;
    }

    /**
     * Render the two-step newsletter form (email step + code verification step)
     * Uses AJAX for smooth step transitions without page reload.
     * @return void
     */
    public function renderNewsletterForm($params = [])
    {
        $title = empty($params['title']) ? '' : $params['title'];
        $title = Dj_App_String_Util::trim($title);

        $cta_text = empty($params['cta_text']) ? '' : $params['cta_text'];
        $cta_text = Dj_App_String_Util::trim($cta_text);

        $render_agree = empty($params['render_agree']) ? 0 : 1;
        $auto_focus = empty($params['auto_focus']) ? 0 : 1;

        $agree_text = '';

        if ($render_agree) {
            $agree_text = empty($params['agree_text']) ? "I agree to be notified" : $params['agree_text'];
            $agree_text = Djebel_App_HTML::encodeEntities($agree_text);
        }

        $email_placeholder = empty($params['email_placeholder']) ? 'Enter your email address' : $params['email_placeholder'];
        $email_placeholder = Dj_App_String_Util::trim($email_placeholder);

        $submit_text = empty($params['submit_text']) ? 'Subscribe' : $params['submit_text'];
        $submit_text = Dj_App_String_Util::trim($submit_text);

        $code_placeholder = empty($params['code_placeholder']) ? 'Enter code' : $params['code_placeholder'];
        $code_placeholder = Dj_App_String_Util::trim($code_placeholder);

        $verify_text = empty($params['verify_text']) ? 'Verify' : $params['verify_text'];
        $verify_text = Dj_App_String_Util::trim($verify_text);

        // Unique ID for multiple forms on the same page, told apart by their params. The same form has
        // the same ID on every visit, so a page that didn't change comes out identical.
        $id_data = [ 'params' => $params, ];
        $form_id = 'djebel-plugin-simple-newsletter-' . Dj_App_Util::generateHash($id_data);
        ?>
        <style>
        /* Honeypot field — visually hidden, kept off-screen */
        .djebel-plugin-simple-newsletter-optional-field {
            position: absolute;
            left: -9999px;
            top: -9999px;
            width: 1px;
            height: 1px;
            overflow: hidden;
            opacity: 0;
            pointer-events: none;
        }

        .djebel-plugin-simple-newsletter-optional-field input {
            position: absolute;
            left: -9999px;
            top: -9999px;
            width: 1px;
            height: 1px;
            border: none;
            background: transparent;
            color: transparent;
        }

        /* Form layout — baseline so the form is usable on any theme; a theme may override */
        .djebel-plugin-simple-newsletter-input-group {
            display: flex;
            flex-direction: column;
            gap: 10px;
            margin: 10px 0;
        }

        .djebel-plugin-simple-newsletter-email-input {
            display: block;
            width: 100%;
            box-sizing: border-box;
            padding: 10px 12px;
            font: inherit;
        }

        .djebel-plugin-simple-newsletter-submit-btn {
            align-self: flex-start;
            padding: 10px 18px;
            font: inherit;
            cursor: pointer;
        }

        .djebel-plugin-simple-newsletter-agree-section {
            margin: 10px 0;
        }

        .djebel-plugin-simple-newsletter-checkbox-label {
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }

        .djebel-plugin-simple-newsletter-code-input {
            max-width: 180px;
            text-align: center;
            letter-spacing: 3px;
            font-size: 1.1em;
        }
        </style>

        <div id="<?php echo $form_id; ?>" class="djebel-plugin-simple-newsletter-wrapper">

            <?php if (!empty($title)) { ?>
                <h3 class="djebel-plugin-simple-newsletter-title"><?php echo Djebel_App_HTML::encodeEntities($title); ?></h3>
            <?php } ?>

            <div class="djebel-plugin-simple-newsletter-msg"></div>

            <!-- Step 1: Email form -->
            <form class="djebel-plugin-simple-newsletter-email-step djebel-plugin-simple-newsletter-form" method="post" action="">
                <?php if (!empty($cta_text)) { ?>
                    <div class="djebel-plugin-simple-newsletter-cta"><?php echo Djebel_App_HTML::encodeEntities($cta_text); ?></div>
                <?php } ?>

                <?php Dj_App_Hooks::doAction('app.plugin.simple_newsletter.form_start'); ?>

                <input type="hidden"
                       name="djebel_plugin_simple_newsletter_website"
                       value=""
                       tabindex="-1"
                       autocomplete="off" />

                <div class="djebel-plugin-simple-newsletter-optional-field">
                    <input type="text"
                           name="djebel_plugin_simple_newsletter_phone"
                           value=""
                           tabindex="-1"
                           autocomplete="off"
                           placeholder="Phone number (optional)" />
                </div>

                <div class="djebel-plugin-simple-newsletter-input-group">
                    <input type="email"
                           name="djebel_plugin_simple_newsletter_email"
                           value=""
                           <?php echo $auto_focus ? 'autofocus="autofocus"' : ''; ?>
                           placeholder="<?php echo Djebel_App_HTML::encodeEntities($email_placeholder); ?>"
                           required="required"
                           class="djebel-plugin-simple-newsletter-email-input" />

                    <button type="submit"
                            class="djebel-plugin-simple-newsletter-submit-btn djebel-plugin-simple-newsletter-join-btn">
                        <?php echo Djebel_App_HTML::encodeEntities($submit_text); ?>
                    </button>
                </div>

                <?php if ($render_agree) { ?>
                    <input type="hidden" name="djebel_plugin_simple_newsletter_gdpr_required" value="1" />
                    <div class="djebel-plugin-simple-newsletter-agree-section">
                        <label class="djebel-plugin-simple-newsletter-checkbox-label">
                            <input type="checkbox"
                                   name="djebel_plugin_simple_newsletter_gdpr_accept"
                                   value="1"
                                   required="required"
                                   class="djebel-plugin-simple-newsletter-checkbox" />
                            <span class="djebel-plugin-simple-newsletter-agree-text"><?php echo $agree_text; ?></span>
                        </label>
                    </div>
                <?php } ?>

                <?php Dj_App_Hooks::doAction('app.plugin.simple_newsletter.form_end'); ?>
            </form>

            <!-- Step 2: Code verification form (hidden by default) -->
            <form class="djebel-plugin-simple-newsletter-code-step djebel-plugin-simple-newsletter-form" style="display:none" method="post" action="">
                <?php Dj_App_Hooks::doAction('app.plugin.simple_newsletter.verify_form_start'); ?>

                <input type="hidden"
                       name="djebel_plugin_simple_newsletter_website"
                       value=""
                       tabindex="-1"
                       autocomplete="off" />

                <div class="djebel-plugin-simple-newsletter-optional-field">
                    <input type="text"
                           name="djebel_plugin_simple_newsletter_phone"
                           value=""
                           tabindex="-1"
                           autocomplete="off"
                           placeholder="Phone number (optional)" />
                </div>

                <input type="hidden" name="djebel_plugin_simple_newsletter_email" value="" class="djebel-plugin-simple-newsletter-hidden-email" />

                <div class="djebel-plugin-simple-newsletter-input-group">
                    <input type="text"
                           name="djebel_plugin_simple_newsletter_code"
                           value=""
                           placeholder="<?php echo Djebel_App_HTML::encodeEntities($code_placeholder); ?>"
                           required="required"
                           maxlength="20"
                           autocomplete="off"
                           class="djebel-plugin-simple-newsletter-email-input djebel-plugin-simple-newsletter-code-input" />

                    <button type="submit"
                            class="djebel-plugin-simple-newsletter-submit-btn djebel-plugin-simple-newsletter-verify-btn">
                        <?php echo Djebel_App_HTML::encodeEntities($verify_text); ?>
                    </button>
                </div>

                <?php Dj_App_Hooks::doAction('app.plugin.simple_newsletter.verify_form_end'); ?>
            </form>
        </div>

        <script>
        (function() {
            var wrapperId = '<?php echo $form_id; ?>';
            var wrapper = document.getElementById(wrapperId);

            if (!wrapper) {
                return;
            }

            var emailForm = wrapper.querySelector('.djebel-plugin-simple-newsletter-email-step');
            var codeForm = wrapper.querySelector('.djebel-plugin-simple-newsletter-code-step');
            var msgDiv = wrapper.querySelector('.djebel-plugin-simple-newsletter-msg');

            function showMsg(text, isSuccess) {
                var cls = isSuccess ? 'app_msg app_success' : 'app_msg app_error';
                var div = document.createElement('div');
                div.className = cls;
                div.textContent = text;
                msgDiv.innerHTML = '';
                msgDiv.appendChild(div);
            }

            function clearMsg() {
                msgDiv.innerHTML = '';
            }

            function setButtonState(btn, disabled, text) {
                btn.disabled = disabled;

                if (text) {
                    btn.textContent = text;
                }
            }

            // Step 1: Email submit
            emailForm.addEventListener('submit', function(e) {
                e.preventDefault();
                clearMsg();

                var emailInput = emailForm.querySelector('input[name="djebel_plugin_simple_newsletter_email"]');
                var email = emailInput.value;

                if (!email) {
                    showMsg('Please enter your email', false);
                    return;
                }

                var joinBtn = emailForm.querySelector('.djebel-plugin-simple-newsletter-join-btn');
                var origText = joinBtn.textContent;
                setButtonState(joinBtn, true, 'Please wait...');

                var formData = new FormData(emailForm);
                formData.append('djebel_plugin_simple_newsletter_action', 'join');

                var xhr = new XMLHttpRequest();
                xhr.open('POST', window.location.href, true);
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

                xhr.onload = function() {
                    var resp = {};

                    try {
                        resp = JSON.parse(xhr.responseText);
                    } catch (ex) {
                        showMsg('An error occurred. Please try again.', false);
                        setButtonState(joinBtn, false, origText);
                        return;
                    }

                    if (resp.status) {
                        // Success: show code form
                        showMsg(resp.msg, true);
                        emailForm.style.display = 'none';
                        codeForm.style.display = '';

                        // Pass email to code form
                        var hiddenEmail = codeForm.querySelector('.djebel-plugin-simple-newsletter-hidden-email');
                        hiddenEmail.value = email;

                        // Focus code input
                        var codeInput = codeForm.querySelector('.djebel-plugin-simple-newsletter-code-input');
                        codeInput.focus();
                    } else {
                        showMsg(resp.msg, false);
                        setButtonState(joinBtn, false, origText);
                    }
                };

                xhr.onerror = function() {
                    showMsg('An error occurred. Please try again.', false);
                    setButtonState(joinBtn, false, origText);
                };

                xhr.send(formData);
            });

            // Step 2: Code verify
            codeForm.addEventListener('submit', function(e) {
                e.preventDefault();
                clearMsg();

                var codeInput = codeForm.querySelector('.djebel-plugin-simple-newsletter-code-input');
                var code = codeInput.value;

                if (!code) {
                    showMsg('Please enter the verification code', false);
                    return;
                }

                var verifyBtn = codeForm.querySelector('.djebel-plugin-simple-newsletter-verify-btn');
                var origText = verifyBtn.textContent;
                setButtonState(verifyBtn, true, 'Please wait...');

                var formData = new FormData(codeForm);
                formData.append('djebel_plugin_simple_newsletter_action', 'verify');

                var xhr = new XMLHttpRequest();
                xhr.open('POST', window.location.href, true);
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

                xhr.onload = function() {
                    var resp = {};

                    try {
                        resp = JSON.parse(xhr.responseText);
                    } catch (ex) {
                        showMsg('An error occurred. Please try again.', false);
                        setButtonState(verifyBtn, false, origText);
                        return;
                    }

                    if (resp.status) {
                        // Success: hide form, show success
                        codeForm.style.display = 'none';
                        showMsg(resp.msg, true);
                    } else {
                        showMsg(resp.msg, false);
                        setButtonState(verifyBtn, false, origText);
                        codeInput.value = '';
                        codeInput.focus();
                    }
                };

                xhr.onerror = function() {
                    showMsg('An error occurred. Please try again.', false);
                    setButtonState(verifyBtn, false, origText);
                };

                xhr.send(formData);
            });
        })();
        </script>
        <?php
    }

    /**
     * The dated CSV a subscription is appended to. Built on first call and memoized, so a
     * request that never records a signup never pays for resolving it.
     * @return string
     */
    public function getFile(): string
    {
        if (empty($this->file)) {
            $file = Dj_App_Util::getCorePrivateDataDir() . '/plugins/djebel-simple-newsletter/{YYYY}/{MM}/data_{YYYY}-{MM}-{DD}.csv';

            $date_tags = [
                'YYYY' => date('Y'),
                'MM' => date('m'),
                'DD' => date('d'),
            ];

            $file = Dj_App_Util::replaceTags($file, $date_tags);
            $this->setFile($file);
        }

        $file = $this->file;
        $file = Dj_App_Hooks::applyFilter( 'app.plugin.simple_newsletter.file', $file );

        return $file;
    }

    /**
     * The salt the subscribe/verify codes are derived from. Resolved on first call and
     * memoized, so a request that never handles a signup never pays for the hash.
     * @return string
     */
    public function getAuthSalt()
    {
        if (!empty($this->auth_salt)) {
            return $this->auth_salt;
        }

        $salt_params = [
            'prefix' => 'dj_snl_',
            'context' => __FILE__,
        ];

        $this->auth_salt = Dj_App_String_Util::generateAuthSalt($salt_params);

        return $this->auth_salt;
    }

    public function setFile(string $file): void
    {
        $file = Dj_App_Hooks::applyFilter( 'app.plugin.simple_newsletter.set_file', $file );
        $this->file = $file;
    }

    /**
     * @param string $file
     * @param array $data
     * @return Dj_App_Result
     */
    public function writeCsv($file, $data = []) {
        $res_obj = new Dj_App_Result();
        $fp = null;

        try {
            Dj_App_Util::microtime( __METHOD__ );
            $dir = dirname($file);

            $mkdir_res_obj = Dj_App_File_Util::mkdir($dir);

            if ($mkdir_res_obj->isError()) {
                throw new Dj_App_Exception('Failed to create directory ' . $dir . ': ' . $mkdir_res_obj->msg);
            }

            $fp = fopen($file, 'ab');

            if (empty($fp)) {
                throw new Dj_App_File_Util_Exception("Couldn't create file", ['dir' => $dir]);
            }

            $fl_res = flock($fp, LOCK_EX);

            if (!$fl_res) {
                throw new Dj_App_File_Util_Exception("Couldn't lock file", ['file' => $file]);
            }

            $file_size = filesize($file);

            // new file so it needs a header
            if ($file_size < 100) {
                $header_cols = array_keys($data); // this is a row
                $header_cols = array_map('Dj_App_String_Util::formatStringId', $header_cols);
                $csv_res = fputcsv($fp, $header_cols, ",", '"', '\\');
            }

            // use csv; keep php 8.x happy and without warnings.
            $csv_res = fputcsv($fp, $data, ",", '"', '\\');

            if (empty($csv_res)) {
                throw new Dj_App_File_Util_Exception("Couldn't write to file", ['file' => $file]);
            }

            $res_obj->status(1);
        } catch (Exception $e) {
            $res_obj->msg = $e->getMessage();
        } finally {
            if (!empty($fp)) {
                flock($fp, LOCK_UN);
                fclose($fp);
            }

            $res_obj->exec_time = Dj_App_Util::microtime( __METHOD__ );
        }

        return $res_obj;
    }

    /**
     * @return static
     */
    public static function getInstance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new static();
        }

        return $instance;
    }
}
