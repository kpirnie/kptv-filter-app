<?php

/**
 * User Management Class
 * 
 * Handles all aspects of user management including:
 * 
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 */

// We don't want to allow direct access to this
defined('KPTV_PATH') || die('No direct script access allowed');

if (! class_exists('KPTV_User')) {

    /**
     * User Management Class
     * 
     * Handles all aspects of user management including:
     * 
     * @since 8.4
     * @author Kevin Pirnie <me@kpirnie.com>
     * @package KP Library
     */
    class KPTV_User extends \KPT\Database
    {

        /**
         * Password hashing algorithm (Argon2ID)
         * @var string
         */
        private const HASH_ALGO = PASSWORD_ARGON2ID;

        // keep password verification work for unknown or inactive accounts
        private const DUMMY_PASSWORD_HASH = '$argon2id$v=19$m=65536,t=4,p=2$dVlNd3doLnpDYi9JVHFieQ$tQHEFLbEYUKsEHH5DBCIYpR2MVWSwSZpCJJecwz/7Kw';

        /**
         * Hashing configuration options
         * Memory: 64MB, Iterations: 4, Threads: 2
         * @var array
         */
        private const HASH_OPTIONS = [
            'memory_cost' => 65536,
            'time_cost'   => 4,
            'threads'     => 2
        ];

        /**
         * Maximum allowed failed login attempts before lockout
         * @var int
         */
        private const MAX_LOGIN_ATTEMPTS = 5;

        /**
         * Account lockout duration in seconds (15 minutes)
         * @var int
         */
        private const LOCKOUT_TIME = 900;

        /**
         * Cookie name for authentication
         * @var string
         */
        private const COOKIE_NAME = 'kpt_auth';

        /**
         * Cookie lifetime in seconds (30 Days)
         * @var int
         */
        private const COOKIE_LIFETIME = 2592000;

        /**
         * Constructor
         * Initializes parent database class
         */
        public function __construct()
        {
            parent::__construct(KPTV::get_setting('database'));
        }

        /**
         * Register a new user account
         *          
         * @return void
         * @throws Exception On validation failure or database error
         */
        public function register(): void
        {

            // hold our errors
            $errors = [];

            // verify the captcha
            if (!$this->verifyRecaptcha('register')) {
                $errors[] = 'reCAPTCHA verification failed. Please try again.';
            }

            // sanitize the input
            $input = $this->sanitizeRegistrationInput($_POST);

            // Validate all registration fields
            $this->validateNameFields($input, $errors);
            $this->validateUsername($input, $errors);
            $this->validateEmail($input, $errors);
            $this->validatePasswords($input, $errors);

            // are there any errors from validating?
            if (! empty($errors)) {

                // process them then return
                $this->processErrors($errors);
                return;
            }

            // try to create the user account
            try {

                // create
                $this->createUserAccount($input);

                // if no exceptions occurred, redirect with a message
                KPTV::message_with_redirect(
                    '/',
                    'success',
                    'Your account has been created, but there is one more step. Please check your email for your activation link.'
                );

                // whoopsie... log the error then process it
            } catch (Exception $e) {
                \KPT\Logger::error('Registration failed', ['message' => $e->getMessage()]);
                $this->processErrors(["Registration failed: " . $e->getMessage()]);
            }
        }

        /**
         * Validate a user's account via activation link
         * 
         * @return void
         * @throws Exception On invalid activation request or database error
         */
        public function validate_user(): void
        {

            // if the querystrings are empty
            if (empty($_GET['v']) || empty($_GET['e'])) {

                // show a message and go no further
                KPTV::show_message('danger', '<p>Please make sure you are clicking the link in the email you received.</p>');
                return;
            }

            // make sure the strings are sanitized
            $hash = \KPT\Sanitize::string($_GET['v']);
            $email = \KPT\Sanitize::string($_GET['e']);

            // try to validate the user
            try {

                // get the user record first
                $user = $this->query('SELECT id FROM kptv_users WHERE u_email = ? AND u_hash = ? AND u_active = 0')
                    ->bind([$email, $hash])
                    ->single()
                    ->fetch();

                // if we don't have a record
                if (! $user) {
                    throw new Exception("Invalid validation request");
                }

                // made it here, so let's try to update the record.
                $success = $this->query('UPDATE kptv_users SET u_active = 1, u_hash = "", u_updated = CURRENT_TIMESTAMP WHERE id = ?')
                    ->bind([$user->id])
                    ->execute();

                // if it was successfully updated
                if ($success) {

                    // send out the welcome email
                    $this->sendWelcomeEmail($email);

                    // show a message and redirect
                    KPTV::message_with_redirect(
                        '/users/login',
                        'success',
                        'Your account is now active, feel free to login.'
                    );

                    // whoops... something went wrong, so throw an exception
                } else {
                    throw new Exception("Validation failed for hash: $hash, email: $email");
                }

                // whoopsie...  
            } catch (Exception $e) {

                // log the error and process it
                \KPT\Logger::error('Account validation failed', ['message' => $e->getMessage()]);
                $this->processErrors(["Account validation failed: " . $e->getMessage()]);
            }
        }

        /**
         * Authenticate and log in a user
         * 
         * @return void
         * @throws Exception On authentication failure
         */
        public function login(): void
        {

            // hold our errors
            $errors = [];

            // verify the captcha
            if (!$this->verifyRecaptcha('login')) {
                $errors[] = 'reCAPTCHA verification failed. Please try again.';
            }

            // hold our variables
            $username = \KPT\Sanitize::username($_POST['frmUsername'] ?? '');
            $password = $_POST['frmPassword'] ?? ''; // this is getting hashed, and is parameterize after that

            // make sure the username and password are both valid
            if (! \KPT\Validate::username($username)) {
                $errors[] = 'The username you have typed in is not valid.';
            }
            if (empty(trim($password))) {
                $errors[] = 'Please enter your password.';
            }

            // if the errors aren't empty
            if (! empty($errors)) {

                // process the errors and return outta here
                $this->processErrors($errors);
                return;
            }

            // try to authenticate
            try {

                // authenticate the user
                $this->authenticateUser($username, $password);

                // throw a message with the redirect
                KPTV::message_with_redirect(
                    '/',
                    'success',
                    'Thanks for logging in. You are all set to proceed.'
                );

                // whoopsie...
            } catch (Exception $e) {

                // log the error and process it
                \KPT\Logger::error('Login failed', ['message' => $e->getMessage()]);
                $this->processErrors(["Login failed: " . $e->getMessage()]);
            }
        }

        /**
         * Destroy user authentication and log out
         * 
         * Clears all authentication data and provides confirmation message.
         * Recommends browser closure for complete session termination.
         * 
         * @return void
         */
        public function logout(): void
        {

            // destroy the user authentication
            $this->destroyCookie();

            // redirect with a message
            KPTV::message_with_redirect(
                '/',
                'success',
                'Thanks for logging out. To fully secure your account, please close your web browser.'
            );
        }

        /**
         * Process password reset request
         * 
         * @return void
         * @throws Exception On validation failure or reset processing error
         */
        public function forgot(): void
        {

            // setup the errors
            $errors = [];

            // verify the captcha
            if (!$this->verifyRecaptcha('forgot_password')) {
                $errors[] = 'reCAPTCHA verification failed. Please try again.';
            }

            // grab the username and email and clean them
            $username = \KPT\Sanitize::username($_POST['frmUsername'] ?? '');
            $email = \KPT\Sanitize::email($_POST['frmEmail'] ?? '');

            // check if the username and email validate
            if (!\KPT\Validate::username($username)) {
                $errors[] = 'The username you typed is not valid.';
            }

            if (!\KPT\Validate::email($email)) {
                $errors[] = 'The email address you typed is not valid.';
            }

            if (!empty($errors)) {
                $this->processErrors($errors);
                return;
            }

            try {
                $this->requestPasswordReset($username, $email);
            } catch (\Throwable $e) {
                \KPT\Logger::error('Could not issue a password reset link.');
            }

            KPTV::message_with_redirect(
                '/users/forgot',
                'success',
                'If the details match an active account, check your inbox for a password reset link.'
            );
        }

        /**
         * Set a new password after a valid reset link is submitted.
         */
        public function resetPassword(): void
        {
            $token = $_POST['reset_token'] ?? '';
            $password = $_POST['frmNewPassword1'] ?? '';
            $confirmation = $_POST['frmNewPassword2'] ?? '';

            if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
                KPTV::message_with_redirect('/users/forgot', 'danger', 'This reset link is invalid or has expired.');
                return;
            }

            $hash = hash('sha256', $token);

            try {
                $user = $this->query('CALL GetPasswordResetUser(?)')
                    ->bind([$hash])
                    ->single()
                    ->fetch();

                if (!$user) {
                    KPTV::message_with_redirect('/users/forgot', 'danger', 'This reset link is invalid or has expired.');
                    return;
                }

                if (!is_string($password) || !\KPT\Validate::passwordStrength($password)
                    || !is_string($confirmation) || $confirmation !== $password
                ) {
                    KPTV::include_view('pages/users/reset', [
                        'resetToken' => $token,
                        'resetError' => 'Enter a strong password and enter it again to confirm.',
                    ]);
                    return;
                }

                $result = $this->query('CALL ConsumePasswordReset(?, ?)')
                    ->bind([$hash, self::hashPassword($password)])
                    ->single()
                    ->fetch();

                if ((int)($result->changed ?? 0) !== 1) {
                    KPTV::message_with_redirect('/users/forgot', 'danger', 'This reset link is invalid or has expired.');
                    return;
                }
            } catch (\Throwable $e) {
                \KPT\Logger::error('Could not complete a password reset.');
                KPTV::message_with_redirect('/users/forgot', 'danger', 'Could not reset your password. Please request a new link.');
                return;
            }

            KPTV::message_with_redirect('/users/login', 'success', 'Your password has been reset. Please sign in again.');
        }

        /**
         * Change current user's password
         * 
         * Process flow:
         * 1. Verify user is logged in
         * 2. Validate current password
         * 3. Validate new password meets requirements
         * 4. Update password in database
         * 5. Send change notification email
         * 
         * @return void
         * @throws Exception On validation failure or database error
         */
        public function change_pass(): void
        {
            $errors = [];
            $user = self::get_current_user();

            if (!$user) {
                KPTV::show_message('danger', '<p>You must be logged in to change your password.</p>');
                return;
            }

            $currentPass = $_POST['frmExistPassword'] ?? '';
            $newPass1 = $_POST['frmNewPassword1'] ?? '';
            $newPass2 = $_POST['frmNewPassword2'] ?? '';

            // Validate current password matches stored hash
            if (!\KPT\Validate::passwordStrength($currentPass)) {
                $errors[] = 'The current password you typed is not valid.';
            } elseif (!$this->verifyCurrentPassword($user->id, $currentPass)) {
                $errors[] = 'Your current password does not match what we have in our system.';
            }

            // Validate new password meets requirements and matches confirmation
            if (!\KPT\Validate::passwordStrength($newPass1)) {
                $errors[] = 'The new password you typed is not valid.';
            } elseif (!\KPT\Validate::confirmed($newPass1, $newPass2)) {
                $errors[] = 'Your new passwords do not match each other.';
            }

            if (!empty($errors)) {
                $this->processErrors($errors);
                return;
            }

            try {
                $this->updatePassword($user->id, $newPass1);
                $this->sendPasswordChangeNotification($user->email);

                KPTV::message_with_redirect(
                    '/',
                    'success',
                    'Your password has successfully been changed.'
                );
            } catch (Exception $e) {
                \KPT\Logger::error('Password change failed', ['message' => $e->getMessage()]);
                $this->processErrors(["Password change failed: " . $e->getMessage()]);
            }
        }

        /**
         * Check if a user is currently logged in
         * 
         * Verifies:
         * 1. Authentication cookie exists
         * 2. Cookie can be decrypted to get user ID
         * 3. User exists in database and is active
         * 
         * @static
         * @return bool True if valid user authentication exists
         */
        public static function is_user_logged_in(): bool
        {
            return self::get_current_user() !== false;
        }

        /**
         * Get current logged in user object
         * 
         * Returns the complete user object from database if:
         * 1. User has valid authentication cookie
         * 2. User exists in database and is active
         * 
         * @static
         * @return object|bool User object if valid authentication, false otherwise
         */
        public static function get_current_user(): object|bool
        {
            if (!isset($_COOKIE[self::COOKIE_NAME])) return false;

            try {
                $decrypted = KPTV::decrypt(base64_decode($_COOKIE[self::COOKIE_NAME]));
                $parts = explode('|', $decrypted, 2);

                if (count($parts) !== 2) return false;

                [$userId, $sessionToken] = $parts;

                if (!ctype_digit($userId) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $sessionToken)) return false;

                $db   = new self();
                $user = $db->query('CALL GetActiveSessionUser(?, ?, ?)')
                    ->bind([$userId, $sessionToken, self::COOKIE_LIFETIME])
                    ->single()
                    ->fetch();

                if (!$user) return false;

                return (object) [
                    'id'        => $user->id,
                    'username'  => $user->u_name,
                    'email'     => $user->u_email,
                    'role'      => $user->u_role,
                    'firstName' => $user->u_fname ?? '',
                    'lastName'  => $user->u_lname ?? '',
                ];
            } catch (Exception $e) {
                return false;
            }
        }

        /**
         * Sanitize registration form input
         * 
         * Processes all registration form fields:
         * - First/last name
         * - Username
         * - Email
         * - Passwords
         * 
         * @param array $input Raw POST data
         * @return array Sanitized input data
         */
        private function sanitizeRegistrationInput(array $input): array
        {
            return [
                'firstName' => \KPT\Sanitize::string($input['frmFirstName'] ?? ''),
                'lastName'  => \KPT\Sanitize::string($input['frmLastName'] ?? ''),
                'username'  => \KPT\Sanitize::string($input['frmUsername'] ?? ''),
                'email'     => \KPT\Sanitize::string($input['frmMainEmail'] ?? ''),
                'password1' => mb_trim($input['frmPassword1']) ?? '',
                'password2' => mb_trim($input['frmPassword2']) ?? ''
            ];
        }

        /**
         * Validate name fields
         * 
         * Checks both first and last names:
         * - Not empty
         * - Valid name format (letters, hyphens, apostrophes)
         * 
         * @param array $input Sanitized input data
         * @param array &$errors Reference to error collection array
         * @return void
         */
        private function validateNameFields(array $input, array &$errors): void
        {
            if (!\KPT\Validate::name($input['firstName']) || !\KPT\Validate::name($input['lastName'])) {
                $errors[] = 'Are you sure your first and last name is correct?';
            }
        }

        /**
         * Validate username
         * 
         * Checks:
         * - Valid format (alphanumeric + underscores)
         * - Not already in use
         * 
         * @param array $input Sanitized input data
         * @param array &$errors Reference to error collection array
         * @return void
         */
        private function validateUsername(array $input, array &$errors): void
        {
            if (!\KPT\Validate::username($input['username'])) {
                $errors[] = 'The username you have typed in is not valid.';
            } elseif ($this->check_username_exists($input['username'])) {
                $errors[] = 'The username you have typed in already exists.';
            }
        }

        /**
         * Validate email
         * 
         * Checks:
         * - Valid email format
         * - Not already registered
         * 
         * @param array $input Sanitized input data
         * @param array &$errors Reference to error collection array
         * @return void
         */
        private function validateEmail(array $input, array &$errors): void
        {
            if (!\KPT\Validate::email($input['email'])) {
                $errors[] = 'The email address you have typed in is not valid.';
            } elseif ($this->check_email_exists($input['email'])) {
                $errors[] = 'The email address you have typed in already exists.';
            }
        }

        /**
         * Validate password fields
         * 
         * Checks:
         * - Password meets complexity requirements
         * - Both password fields match
         * 
         * @param array $input Sanitized input data
         * @param array &$errors Reference to error collection array
         * @return void
         */
        private function validatePasswords(array $input, array &$errors): void
        {
            if (!\KPT\Validate::passwordStrength($input['password1'])) {
                $errors[] = 'The password you typed is not valid.';
            } elseif ($input['password1'] !== $input['password2']) {
                $errors[] = 'Your passwords do not match each other.';
            }
        }

        /**
         * Hash a password for a new user account.
         *
         * @param string $password Validated password
         * @return string
         */
        public static function hashPassword(string $password): string
        {
            return password_hash($password, self::HASH_ALGO, self::HASH_OPTIONS);
        }

        /**
         * Create a new user account in database
         * 
         * Process:
         * 1. Generate activation hash
         * 2. Hash password directly (NO ENCRYPTION)
         * 3. Insert new user record
         * 4. Send activation email
         * 
         * @param array $input Validated registration data
         * @return void
         * @throws Exception On database insertion failure
         */
        private function createUserAccount(array $input): void
        {
            $hash = bin2hex(random_bytes(32));

            // Hash password directly - NO ENCRYPTION
            $password = self::hashPassword($input['password2']);

            $userId = $this->query('INSERT INTO kptv_users (u_name, u_pass, u_hash, u_email, u_lname, u_fname, u_created) 
                                   VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)')
                ->bind([
                    $input['username'],
                    $password,
                    $hash,
                    $input['email'],
                    $input['lastName'],
                    $input['firstName']
                ])
                ->execute();

            if (!$userId) {
                throw new Exception("Failed to create user account");
            }

            $this->sendActivationEmail($input['firstName'], $input['email'], $hash);
        }

        /**
         * Check if username exists in database
         * 
         * @param string $username Username to check
         * @return bool True if username exists
         */
        private function check_username_exists(string $username): bool
        {
            $result = $this->query('SELECT id FROM kptv_users WHERE u_name = ?')
                ->bind([$username])
                ->single()
                ->fetch();

            return $result !== false;
        }

        /**
         * Check if email exists in database
         * 
         * @param string $email Email to check
         * @return bool True if email exists
         */
        private function check_email_exists(string $email): bool
        {
            $result = $this->query('SELECT id FROM kptv_users WHERE u_email = ?')
                ->bind([$email])
                ->single()
                ->fetch();

            return $result !== false;
        }

        /**
         * Send account activation email
         * 
         * @param string $name User's first name
         * @param string $email User's email address
         * @param string $hash Activation hash
         * @return void
         */
        private function sendActivationEmail(string $name, string $email, string $hash): void
        {
            $activationLink = sprintf(
                '%svalidate?v=%s&e=%s',
                KPTV_URI,
                urlencode($hash),
                urlencode($email)
            );

            $message = sprintf(
                "<h1>Welcome</h1>
                <p>Hey %s, thanks for signing up. There is one more step... you will need to activate your account.</p>
                <p>Please click this link to finalize your registration: <a href='%s'>%s</a></p>
                <p>Thanks,<br />Kevin</p>",
                htmlspecialchars($name),
                $activationLink,
                $activationLink
            );

            KPTV::send_email([$email, $name], 'There\'s One Last Step', $message);
        }

        /**
         * Send welcome email after successful activation
         * 
         * @param string $email User's email address
         * @return void
         */
        private function sendWelcomeEmail(string $email): void
        {
            KPTV::send_email(
                [$email, ''],
                'Welcome',
                '<h1>Welcome</h1><p>Your account is now active. Thanks for joining us.</p>'
            );
        }

        /**
         * Send password change notification email
         * 
         * @param string $email User's email address
         * @return void
         */
        private function sendPasswordChangeNotification(string $email): void
        {
            KPTV::send_email(
                [$email, ''],
                'Password Changed',
                '<p>This message is to notify you that your password has been changed. If you did not initiate this, please go to the site and hit the "Forgot My Password" button.</p>'
            );
        }

        /**
         * Authenticate user credentials
         * 
         * Process:
         * 1. Retrieve user record by username
         * 2. Check account lock status
         * 3. Verify password against stored hash (NO DECRYPTION)
         * 4. Reset failed attempts on success
         * 5. Rehash password if needed
         * 6. Set encrypted cookie with user ID
         * 
         * @param string $username
         * @param string $password
         * @return void
         * @throws Exception On authentication failure
         */
        private function authenticateUser(string $username, string $password): void
        {

            $user = $this->query('CALL GetActiveLoginCredential(?)')
                ->bind([$username])
                ->single()
                ->fetch();

            $currentHash = $user->u_pass ?? self::DUMMY_PASSWORD_HASH;
            $passwordMatches = password_verify($password, $currentHash);

            if (!$user || $user->is_locked || !$passwordMatches) {
                if ($user && !$user->is_locked) {
                    $this->incrementLoginAttempts((int)$user->id, $currentHash);
                }
                throw new Exception('Invalid username or password.');
            }

            $passwordHash = password_needs_rehash($currentHash, self::HASH_ALGO, self::HASH_OPTIONS)
                ? self::hashPassword($password)
                : $currentHash;

            // regenerate session ID to prevent fixation attacks
            if (!\KPT\Session::regenerate(true)) {
                throw new Exception('Could not start your session.');
            }

            // issue the session only if the verified credentials and access are still current
            $sessionToken = \KPT\Crypto::generateToken(48);
            $result = $this->query('CALL IssueUserSession(?, ?, ?, ?)')
                ->bind([$user->id, $currentHash, $passwordHash, $sessionToken])
                ->single()
                ->fetch();

            if ((int)($result->changed ?? 0) !== 1) {
                throw new Exception('Invalid username or password.');
            }

            // encrypt both user ID and session token together
            $payload = base64_encode(KPTV::encrypt($user->id . '|' . $sessionToken));

            // set out cookie
            setcookie(
                self::COOKIE_NAME,
                $payload,
                [
                    'expires'  => time() + self::COOKIE_LIFETIME,
                    'path'     => '/',
                    'domain'   => '',
                    'secure'   => true,
                    'httponly' => true,
                    'samesite' => 'Lax'
                ]
            );
        }

        /**
         * Increment failed login attempts and lock account if threshold reached
         * 
         * @param int $userId
         * @param string $currentHash The credential checked by this attempt
         * @return void
         */
        private function incrementLoginAttempts(int $userId, string $currentHash): void
        {
            $this->query('CALL RecordFailedLogin(?, ?, ?, ?)')
                ->bind([$userId, $currentHash, self::MAX_LOGIN_ATTEMPTS, self::LOCKOUT_TIME])
                ->execute();
        }

        /**
         * Issue a reset link for an active account.
         */
        private function requestPasswordReset(string $username, string $email): void
        {
            $token = bin2hex(random_bytes(32));
            $user = $this->query('CALL IssuePasswordReset(?, ?, ?)')
                ->bind([$username, $email, hash('sha256', $token)])
                ->single()
                ->fetch();

            if (!$user) {
                return;
            }

            // Keep the token in the URL fragment so it stays out of HTTP request logs.
            $url = KPTV_URI . 'users/reset#' . $token;
            $link = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
            $details = 'This link expires in 30 minutes and can be used once. If you did not request it, you can ignore this email.';
            $message = '<p><a href="' . $link . '">Reset your password</a></p>'
                . '<p>' . $details . '</p><p>Thanks,<br />Kevin</p>';
            $plainText = "Reset your password: {$url}\n\n{$details}\n\nThanks,\nKevin";

            if (!KPTV::send_email([$user->u_email, ''], 'Reset Your Password', $message, allowDebug: false, plainText: $plainText)) {
                \KPT\Logger::error('Could not send a password reset email.');
            }
        }

        /**
         * Verify current password matches stored hash
         * 
         * @param int $userId
         * @param string $password
         * @return bool True if password matches
         */
        private function verifyCurrentPassword(int $userId, string $password): bool
        {
            $result = $this->query('SELECT u_pass FROM kptv_users WHERE id = ?')
                ->bind([$userId])
                ->single()
                ->fetch();

            if (!$result) {
                return false;
            }

            // Verify password directly - NO DECRYPTION
            return password_verify($password, $result->u_pass);
        }

        /**
         * Update user password in database
         * 
         * @param int $userId
         * @param string $newPassword
         * @return void
         * @throws Exception On update failure
         */
        private function updatePassword(int $userId, string $newPassword): void
        {
            // Hash password directly - NO ENCRYPTION
            $passwordHash = password_hash($newPassword, self::HASH_ALGO, self::HASH_OPTIONS);

            $success = $this->query('UPDATE kptv_users SET u_pass = ?, session_token = NULL, password_reset_hash = NULL,
                    password_reset_expires = NULL, login_attempts = 0, locked_until = NULL, u_updated = CURRENT_TIMESTAMP WHERE id = ?')
                ->bind([$passwordHash, $userId])
                ->execute();

            if (!$success) {
                throw new Exception("Failed to update password for user ID: $userId");
            }
        }

        /**
         * Process and display errors
         * 
         * Formats error messages as HTML list and redirects back
         * to referring page with error display.
         * 
         * @param array $errors Array of error messages
         * @return void
         */
        private function processErrors(array $errors): void
        {
            $referrer = \KPT\Http::getUserReferer();
            $message = '<ul class="uk-list uk-list-disc">';

            foreach ($errors as $error) {
                $message .= "<li>" . htmlspecialchars($error) . "</li>";
            }
            $message .= '</ul>';

            KPTV::message_with_redirect(
                $referrer ?? '/',
                'danger',
                $message
            );
        }

        /**
         * Destroy user authentication cookie
         * 
         * Clears authentication by clearing the cookie
         * 
         * @return void
         */
        private function destroyCookie(): void
        {
            // invalidate server-side session token
            if (isset($_COOKIE[self::COOKIE_NAME])) {
                try {
                    $decrypted = KPTV::decrypt(base64_decode($_COOKIE[self::COOKIE_NAME]));
                    $parts     = explode('|', $decrypted, 2);
                    if (count($parts) === 2 && ctype_digit($parts[0]) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $parts[1])) {
                        $this->query('CALL RevokeUserSession(?, ?)')
                            ->bind([$parts[0], $parts[1]])
                            ->execute();
                    }
                } catch (Exception $e) {
                    // cookie was malformed, nothing to invalidate
                }
            }

            // expire the cookie client-side
            setcookie(
                self::COOKIE_NAME,
                '',
                [
                    'expires'  => time() - 3600,
                    'path'     => '/',
                    'domain'   => '',
                    'secure'   => true,
                    'httponly' => true,
                    'samesite' => 'Strict'
                ]
            );
        }

        /**
         * Get total count of users in system
         * 
         * @return int Number of registered users
         */
        public function get_total_users_count(): int
        {
            $result = $this->query('SELECT COUNT(id) as total FROM kptv_users')
                ->single()
                ->fetch();
            return $result ? (int)$result->total : 0;
        }

        /**
         * Get paginated list of users
         * 
         * @param int $limit Number of users per page
         * @param int $offset Pagination offset
         * @return array User records
         */
        public function get_users_paginated(int $limit, int $offset): array
        {
            $query = 'SELECT * FROM kptv_users ORDER BY u_created DESC LIMIT ? OFFSET ?';
            return $this->query($query)->bind([$limit, $offset])->many()->fetch();
        }

        /**
         * Toggle user active status
         * 
         * Prevents users from changing their own status
         * 
         * @param int $userId User ID to toggle
         * @param int $currentUserId Current admin's user ID
         * @return void
         * @throws Exception If attempting to change own status
         */
        private function toggle_user_active_status(int $userId, int $currentUserId): void
        {
            if ($userId === $currentUserId) {
                throw new Exception('You cannot change your own status');
            }

            $current = $this->query('SELECT u_active FROM kptv_users WHERE id = ?')
                ->bind([$userId])
                ->single()
                ->fetch();

            if ($current) {
                $newStatus = $current->u_active ? 0 : 1;
                $this->query('UPDATE kptv_users SET u_active = ? WHERE id = ?')
                    ->bind([$newStatus, $userId])
                    ->execute();
            }
        }

        /**
         * Unlock user account
         * 
         * Resets failed login attempts and clears lockout timer
         * 
         * @param int $userId User ID to unlock
         * @return void
         */
        private function unlock_user_account(int $userId): void
        {
            $this->query('UPDATE kptv_users SET login_attempts = 0, locked_until = NULL WHERE id = ?')
                ->bind([$userId])
                ->execute();
        }

        /**
         * Delete user account and related data
         * 
         * Prevents users from deleting their own accounts
         * Deletes from all related tables:
         * - streams
         * - stream_filters
         * - stream_other
         * - stream_providers
         * 
         * @param int $userId User ID to delete
         * @param int $currentUserId Current admin's user ID
         * @return void
         * @throws Exception If attempting to delete own account
         */
        private function delete_user(int $userId, int $currentUserId): void
        {
            if ($userId === $currentUserId) {
                throw new Exception('You cannot delete your own account');
            }

            $prefix = TBL_PREFIX;

            // Delete from all related tables
            $this->query("DELETE FROM {$prefix}streams WHERE u_id = ?")->bind([$userId])->execute();
            $this->query("DELETE FROM {$prefix}stream_filters WHERE u_id = ?")->bind([$userId])->execute();
            $this->query("DELETE FROM {$prefix}stream_other WHERE u_id = ?")->bind([$userId])->execute();
            $this->query("DELETE FROM {$prefix}stream_providers WHERE u_id = ?")->bind([$userId])->execute();

            // Delete the user
            $this->query("DELETE FROM {$prefix}users WHERE id = ?")->bind([$userId])->execute();
        }

        /**
         * Update user information
         * 
         * Validates and updates:
         * - First name
         * - Last name
         * - Email address
         * - Role/permissions
         * 
         * Prevents users from removing their own admin privileges
         * 
         * @param array $data {
         *     @type int $id User ID
         *     @type string $u_fname First name
         *     @type string $u_lname Last name
         *     @type string $u_email Email address
         *     @type int $u_role Role/permissions level
         * }
         * @param int $currentUserId Current admin's user ID
         * @return void
         * @throws Exception On validation failure or security violation
         */
        private function update_user(array $data, int $currentUserId): void
        {
            // Validate email format
            if (!\KPT\Validate::email($data['u_email'])) {
                throw new Exception('Invalid email address');
            }

            // Prevent removing own admin privileges
            if ($data['id'] === $currentUserId && $data['u_role'] != 99) {
                throw new Exception('You cannot remove your own admin privileges');
            }

            // execute the update
            $this->query('UPDATE kptv_users SET u_fname = ?, u_lname = ?, u_email = ?, u_role = ?, u_updated = CURRENT_TIMESTAMP WHERE id = ?')
                ->bind([
                    $data['u_fname'],
                    $data['u_lname'],
                    $data['u_email'],
                    $data['u_role'],
                    $data['id']
                ])
                ->execute();
        }

        /**
         * Handles the user management posts
         * 
         * @return void
         * @throws Exception On validation failure or security violation
         */
        public function handle_posts(): void
        {

            // grab the "global" items we'll need in here
            $action = \KPT\Sanitize::string($_POST['action'] ?? '');
            $userId = \KPT\Sanitize::int((int)($_POST['user_id']) ?? 0);
            $currentUser = KPTV_User::get_current_user();

            // Get pagination parameters from request
            $currentPage = \KPT\Sanitize::int($_GET['page'] ?? 1);
            $perPage = \KPT\Sanitize::int($_GET['per_page'] ?? 25);

            // switch the action we need to take
            switch ($action) {
                case 'toggle_active':

                    // toggle the user active status
                    $this->toggle_user_active_status($userId, $currentUser->id);
                    KPTV::message_with_redirect(
                        '/admin/users?page=' . $currentPage . '&per_page=' . $perPage,
                        'success',
                        'User status updated successfully.'
                    );
                    break;

                case 'unlock':

                    // unlock/lock the user account
                    $this->unlock_user_account($userId);
                    KPTV::message_with_redirect(
                        '/admin/users?page=' . $currentPage . '&per_page=' . $perPage,
                        'success',
                        'User account unlocked successfully.'
                    );
                    break;

                case 'delete':

                    // delete a user
                    $this->delete_user($userId, $currentUser->id);
                    KPTV::message_with_redirect(
                        '/admin/users?page=' . $currentPage . '&per_page=' . $perPage,
                        'success',
                        'User deleted successfully.'
                    );
                    break;

                case 'update':

                    // hold the data to update the user
                    $data = [
                        'u_fname' => \KPT\Sanitize::string($_POST['u_fname'] ?? ''),
                        'u_lname' => \KPT\Sanitize::string($_POST['u_lname'] ?? ''),
                        'u_email' => \KPT\Sanitize::email($_POST['u_email'] ?? ''),
                        'u_role' => \KPT\Sanitize::int((int) ($_POST['u_role'] ?? 0)),
                        'id' => $userId
                    ];

                    // update the user
                    $this->update_user($data, $currentUser->id);
                    KPTV::message_with_redirect(
                        '/admin/users?page=' . $currentPage . '&per_page=' . $perPage,
                        'success',
                        'User updated successfully.'
                    );
                    break;
            }
        }

        /**
         * Verify reCAPTCHA response token against Google's API
         */
        private function verifyRecaptcha(string $action): bool
        {
            $token = $_POST['g-recaptcha-response'] ?? '';
            if (!is_string($token) || $token === '') return false;

            $secret = KPTV::get_setting('recaptcha')?->secretkey ?? '';
            if (empty($secret)) return false;

            $rsp = \KPT\Curl::post('https://www.google.com/recaptcha/api/siteverify', [
                'body' => http_build_query([
                    'secret'   => $secret,
                    'response' => $token,
                    'remoteip' => \KPT\Http::getUserIp(),
                ]),
                'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            ]);

            if (\KPT\Curl::isError($rsp)) return false;

            $data = json_decode(\KPT\Curl::retrieveBody($rsp));

            $expectedHost = parse_url(KPTV_URI, PHP_URL_HOST);
            $hostname = $data?->hostname ?? null;

            return $data?->success === true
                && ($data?->score ?? 0) >= 0.5
                && ($data?->action ?? '') === $action
                && is_string($expectedHost) && $expectedHost !== ''
                && is_string($hostname) && strcasecmp($hostname, $expectedHost) === 0;
        }

        /**
         * Regenerate the export token for a user
         */
        public function regenerateExportToken(): void
        {
            $user = self::get_current_user();
            if (!$user) {
                KPTV::message_with_redirect('/', 'danger', 'You must be logged in.');
                return;
            }

            try {
                if (KPTV::getExportToken((int)$user->id, replace: true) === '') {
                    throw new Exception('No active user found for export-token rotation.');
                }
            } catch (\Throwable $e) {
                \KPT\Logger::error('Export token rotation failed', ['user_id' => $user->id]);
                KPTV::message_with_redirect('/users/changepass', 'danger', 'Could not regenerate your export token.');
                return;
            }

            // invalidate the cache
            \KPT\Cache::delete('export_token_' . $user->id);

            KPTV::message_with_redirect(
                '/users/changepass',
                'warning',
                'Your export token has been regenerated. All existing playlist URLs and IPTV app connections will need to be updated.'
            );
        }
    }
}
