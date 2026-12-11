<?php

/**
 * Shared state for the email-verification gate.
 *
 * Lives in lib/ because two entry points need it and they are loaded
 * independently: hooks.php (loaded by WHMCS only while the addon is active) and
 * vpnhoodverify.php (loaded when an admin opens the addon, or a client opens the
 * gate page). Neither can rely on the other having been included.
 *
 * The one rule this class encodes: WHMCS's own per-user tblusers.email_verified_at
 * is the ONLY authority on whether an address is confirmed. We never keep a
 * verified-flag of our own, so there is nothing here that can drift out of step
 * with what WHMCS itself believes.
 */

namespace WHMCS\Module\Addon\VpnHoodVerify;

use WHMCS\Database\Capsule;

class VerifyGate
{
    public const MODULE = 'vpnhoodverify';

    public const SCOPE_NEW = 'New clients only';
    public const SCOPE_ALL = 'Every client';

    /**
     * Pages a gated client may still reach.
     *
     * This list is what keeps the gate escapable, and it is not optional. WHMCS's
     * verification link lives 60 minutes, and WHMCS's own advice for an expired one
     * is "login to the client area to request a new link" — so a gate that bounced
     * every page would make recovery literally impossible. Logout, WHMCS's own
     * verification handler, and password reset always stay open.
     */
    private const ALWAYS_ALLOWED = ['logout', 'verifyemail', 'password-reset', 'pwreset'];

    /**
     * What this request already looked up, so the load-time gate, the client-area
     * hook and the footer don't ask the database again: each client's scope, owner
     * user and confirmation. Never kept across requests; forget() empties it for a
     * caller that changes those within one (the tests).
     */
    private static array $scopes = [];
    private static array $owners = [];
    private static array $verified = [];

    /** Empties this request's lookups (see above). */
    public static function forget(): void
    {
        self::$scopes = self::$owners = self::$verified = [];
    }

    /** One fresh link every five minutes per client and five a day, so the resend can't flood anyone's inbox. */
    private const RESEND_GAP_SECONDS = 300;
    private const RESEND_DAY_LIMIT = 5;
    private const RESEND_LOG = 'VpnHood! Verify: a fresh confirmation link was sent to the account owner';

    /**
     * Addon settings as WHMCS stored them in tbladdonmodules.
     *
     * Note WHMCS writes a 'yesno' field as 'on' (or nothing at all), not 'yes' —
     * both spellings are accepted here for the same reason PartnerRepository does.
     *
     * @return array{enabled:bool, scope:string, cutoff:string, extraPages:string[]}
     */
    public static function settings(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $rows = Capsule::table('tbladdonmodules')
            ->where('module', self::MODULE)
            ->pluck('value', 'setting');

        $enabled = in_array((string) ($rows['GateEnabled'] ?? ''), ['on', 'yes', '1'], true);

        $extra = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) ($rows['ExtraAllowedPages'] ?? ''))
        )));

        return $cached = [
            'enabled'    => $enabled,
            'scope'      => (string) ($rows['GateScope'] ?? self::SCOPE_NEW),
            'cutoff'     => trim((string) ($rows['CutoffDate'] ?? '')),
            'extraPages' => $extra,
        ];
    }

    /**
     * Whether the gate applies to this client at all.
     *
     * "New clients only" keys on tblclients.datecreated because switching WHMCS's
     * EnableEmailVerification on does NOT mail existing clients — they read as
     * unverified forever without ever having been sent a link. Gating them would
     * bar people who were never given the chance, so the cutoff (stamped at
     * activation) draws the line at the day the gate was turned on.
     *
     * A missing or malformed cutoff means we cannot tell who is new, so nobody is
     * gated — same fail-open posture as the rest of this module.
     */
    public static function clientInScope(int $clientId, array $settings): bool
    {
        if ($settings['scope'] === self::SCOPE_ALL) {
            return true;
        }

        $cutoff = $settings['cutoff'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoff)) {
            return false;
        }

        $key = $clientId . '|' . $cutoff;

        return self::$scopes[$key] ??= Capsule::table('tblclients')
            ->where('id', $clientId)
            ->where('datecreated', '>=', $cutoff)
            ->exists();
    }

    /** Whether the gate holds this client now: enforcing, in scope, owner unconfirmed. */
    public static function isHeld(int $clientId): bool
    {
        $settings = self::settings();

        return $clientId > 0 && $settings['enabled'] && self::clientInScope($clientId, $settings)
            && !self::isClientVerified($clientId);
    }

    /** The client's email address, or '' when there is no such client. */
    public static function clientEmail(int $clientId): string
    {
        return (string) Capsule::table('tblclients')->where('id', $clientId)->value('email');
    }

    /**
     * The person who answers for the client: the account's owner user
     * (tblusers_clients.owner). Their own confirmation (tblusers.email_verified_at)
     * is what the gate reads, never the account's contact address: Account Details
     * edits tblclients.email without touching the owner's sign-in address, so a
     * confirmed customer who changes it must stay confirmed, and a held one must not
     * open the gate by pointing it at somebody else's confirmed address. An account
     * with no owner row (none should exist) falls back to the user its address names.
     */
    public static function ownerUser(int $clientId): ?\WHMCS\User\User
    {
        if ($clientId <= 0) {
            return null;
        }
        if (array_key_exists($clientId, self::$owners)) {
            return self::$owners[$clientId];
        }

        return self::$owners[$clientId] = self::findOwnerUser($clientId);
    }

    private static function findOwnerUser(int $clientId): ?\WHMCS\User\User
    {
        $userId = (int) Capsule::table('tblusers_clients')
            ->where('client_id', $clientId)
            ->where('owner', 1)
            ->value('auth_user_id');
        if ($userId > 0) {
            return \WHMCS\User\User::find($userId);
        }

        $email = strtolower(trim(self::clientEmail($clientId)));

        return $email !== '' ? \WHMCS\User\User::where('email', $email)->first() : null;
    }

    /** Whether WHMCS has seen the client's owner confirm their sign-in address. */
    public static function isClientVerified(int $clientId): bool
    {
        if (!array_key_exists($clientId, self::$verified)) {
            $user = self::ownerUser($clientId);
            self::$verified[$clientId] = $user !== null && (bool) $user->emailVerified();
        }

        return self::$verified[$clientId];
    }

    /** The address the gate page names and mails: the owner's sign-in address. */
    public static function ownerEmail(int $clientId): string
    {
        $user = self::ownerUser($clientId);

        return $user !== null ? (string) $user->email : '';
    }

    /** WHMCS's own verification mail, to the client's owner (see sendVerificationEmail). */
    public static function sendVerificationEmailToOwner(int $clientId): bool
    {
        try {
            $user = self::ownerUser($clientId);

            return $user !== null && (bool) $user->sendEmailVerification();
        } catch (\Throwable $e) {
            logModuleCall(self::MODULE, 'sendVerificationEmailToOwner', (string) $clientId, $e->getMessage(), '');
            return false;
        }
    }

    /**
     * Why the gate page can't send a fresh link now, or '' when it can: 'recent' within
     * five minutes of the last one, 'daily' once five went in a day. Counted from the
     * activity log line each sent link leaves, per client.
     */
    public static function resendRefusal(int $clientId): string
    {
        $sentSince = fn (int $seconds): int => Capsule::table('tblactivitylog')
            ->where('userid', $clientId)
            ->where('description', self::RESEND_LOG)
            ->where('date', '>=', date('Y-m-d H:i:s', time() - $seconds))
            ->count();

        if ($sentSince(self::RESEND_GAP_SECONDS) > 0) {
            return 'recent';
        }

        return $sentSince(86400) >= self::RESEND_DAY_LIMIT ? 'daily' : '';
    }

    /** The activity log line that counts a sent link (see resendRefusal). */
    public static function recordResend(int $clientId): void
    {
        logActivity(self::RESEND_LOG, $clientId);
    }

    /**
     * Whether the current request is the shopping cart itself (cart.php), as
     * opposed to the admin area, an API call, a cron run or a CLI script — all of
     * which also fire AfterShoppingCartCheckout when they create an order.
     */
    public static function isCartRequest(): bool
    {
        return basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'cart.php';
    }

    /** The client an order belongs to, or 0 when there is no such order. */
    public static function orderClientId(int $orderId): int
    {
        if ($orderId <= 0) {
            return 0;
        }

        return (int) Capsule::table('tblorders')->where('id', $orderId)->value('userid');
    }

    /**
     * The invoice the gate page should point at once the address is confirmed:
     * the given one, provided it belongs to this client and is still unpaid.
     * Anything else returns 0 — the id arrives on the query string, and a client
     * must never be shown a link to an invoice that is not theirs.
     */
    public static function pendingInvoiceId(int $clientId, int $invoiceId): int
    {
        if ($clientId <= 0 || $invoiceId <= 0) {
            return 0;
        }

        $owned = Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->where('userid', $clientId)
            ->where('status', 'Unpaid')
            ->exists();

        return $owned ? $invoiceId : 0;
    }

    /**
     * Absolute URL of the gate page, optionally carrying the invoice that is
     * waiting on the confirmation. Absolute because the checkout hook has no
     * $vars['systemurl'] to lean on the way ClientAreaPage does.
     */
    public static function gateUrl(int $invoiceId = 0): string
    {
        $url = rtrim(self::systemUrl(), '/') . '/index.php?m=' . self::MODULE;

        return $invoiceId > 0 ? $url . '&invoice=' . $invoiceId : $url;
    }

    /** WHMCS's System URL, as an admin set it. */
    private static function systemUrl(): string
    {
        return (string) Capsule::table('tblconfiguration')
            ->where('setting', 'SystemURL')
            ->value('value');
    }

    /**
     * The checkout hold, as a decision: where a freshly checked-out order should
     * be redirected instead of the payment gateway, or '' to let WHMCS carry on.
     *
     * '' whenever this is not the buyer's own cart request. WHMCS fires
     * AfterShoppingCartCheckout for every order it creates — localAPI('AddOrder')
     * from the Partner Hub, vpnhoodiap and scripts, and the admin order form
     * included — and a redirect-and-exit there would kill the caller mid-request.
     * So the order must come from cart.php with its owner logged in, be in scope,
     * and belong to an address WHMCS has not seen confirmed.
     */
    public static function checkoutHoldUrl(int $orderId, int $invoiceId): string
    {
        if (!self::isCartRequest()) {
            return '';
        }

        $settings = self::settings();
        if (!$settings['enabled']) {
            return '';
        }

        $clientId = self::orderClientId($orderId);
        if ($clientId <= 0 || $clientId !== (int) ($_SESSION['uid'] ?? 0)) {
            return '';
        }
        if (!self::clientInScope($clientId, $settings) || self::isClientVerified($clientId)) {
            return '';
        }

        return self::gateUrl($invoiceId);
    }

    /**
     * The gate, decided while WHMCS loads the hooks, before the page's own code
     * runs: where a held client's request goes instead, or '' to let it through.
     *
     * ClientAreaPage fires only after a page's code has run, and that code acts: the
     * invoice page and the cart's finish page build the payment gateway's link, and
     * a gateway may start a payment then; the client area takes its forms. So a held
     * client's request to one of WHMCS's own scripts in its root folder is turned
     * away here, unless pageAllowed lets it through. One exception keeps every
     * escape the hook knows: a GET of an index.php route (a WHMCS page such as
     * announcements, which ExtraAllowedPages may name by the page name only the hook
     * sees) is left to the ClientAreaPage hook, as routes start no payment; any other
     * method on one is held here, but a sign-in or a password reset. An addon's page
     * (index.php?m=<addon>) is decided here, as its code runs before any hook. Scripts outside the root
     * folder (payment callbacks, the module APIs, single sign-on) are never held.
     */
    public static function loadTimeHoldUrl(): string
    {
        if (defined('ADMINAREA') || empty($_SERVER['REQUEST_METHOD']) || !self::isRootScript()) {
            return '';
        }

        $clientId = (int) ($_SESSION['uid'] ?? 0);
        if ($clientId <= 0) {
            return ''; // not logged in: login, register and the cart stay open
        }

        $settings = self::settings();
        if (!$settings['enabled']) {
            return '';
        }

        $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '.php');
        if (self::pageAllowed($page, $settings)) {
            return '';
        }

        if ($page === 'index') {
            // an addon's page (index.php?m=<addon>) runs that addon's code before any hook, and pageAllowed has
            // already said whether it is one that stays open: decided here, whatever the method. Only a real
            // route's GET or HEAD is left to the hook, which alone knows its page name.
            $route = self::frontControllerRoute();
            $isRead = in_array(strtoupper((string) $_SERVER['REQUEST_METHOD']), ['GET', 'HEAD'], true);
            $isAddonPage = $route === '' && ($_GET['m'] ?? '') !== '';
            if ($route !== null && !$isAddonPage && ($isRead || self::isAlwaysOpenRoute($route))) {
                return '';
            }
        }

        if (!self::clientInScope($clientId, $settings) || self::isClientVerified($clientId)) {
            return '';
        }

        $invoiceId = 0;
        if ($page === 'viewinvoice') {
            $id = $_GET['id'] ?? '';
            $invoiceId = is_string($id) && ctype_digit($id) ? self::pendingInvoiceId($clientId, (int) $id) : 0;
        }

        return self::gateUrl($invoiceId);
    }

    /**
     * Whether the request runs one of WHMCS's own scripts in its root folder
     * (index.php, clientarea.php, cart.php, viewinvoice.php...), the pages a client
     * browses; not a module's file, a payment callback, the API or single sign-on.
     */
    private static function isRootScript(): bool
    {
        $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
        if ($script === '' || !defined('ROOTDIR')) {
            return false;
        }

        $folder = realpath(dirname($script));

        return $folder !== false && $folder === realpath((string) ROOTDIR);
    }

    /** Routes a held client may still post to: signing in again and resetting a password. */
    private static function isAlwaysOpenRoute(string $route): bool
    {
        return $route === '/login' || str_starts_with($route, '/login/')
            || $route === '/password/reset' || str_starts_with($route, '/password/reset/');
    }

    /**
     * Whether WHMCS itself has seen this address confirmed, read per user from
     * tblusers.email_verified_at. Deliberately independent of the global
     * EnableEmailVerification switch: that setting decides whether WHMCS *mails*
     * a link, not whether an address is confirmed, and the gate must keep letting
     * verified people through even if an admin turns the switch back off.
     */
    public static function isEmailVerified(string $email): bool
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return false;
        }

        $user = \WHMCS\User\User::where('email', $email)->first();

        return $user !== null && (bool) $user->emailVerified();
    }

    /**
     * Ask WHMCS to issue its own verification mail for the address.
     *
     * Works with the global switch off (WHMCS still mints the token), which is what
     * lets the gate page stay an escape route regardless of how the install is
     * configured. The link WHMCS sends lives 60 minutes, so this has to be callable
     * again rather than assume one mail is enough. Best-effort: a mail that cannot
     * be sent must never break the page that offers it.
     */
    public static function sendVerificationEmail(string $email): bool
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return false;
        }

        try {
            $user = \WHMCS\User\User::where('email', $email)->first();
            if ($user === null) {
                return false;
            }
            return (bool) $user->sendEmailVerification();
        } catch (\Throwable $e) {
            logModuleCall(self::MODULE, 'sendVerificationEmail', $email, $e->getMessage(), '');
            return false;
        }
    }

    /**
     * WHMCS's stock wording for its own "verify your email" banner, and what to add
     * to it. The banner sits at the top of every client-area page (the gate page
     * included) while an address is unconfirmed, and never mentions the one place
     * the mail usually is.
     */
    private const WHMCS_VERIFY_BANNER = 'Please check your email and follow the link to verify your email address.';
    private const SPAM_HINT = " Can't find it? Check your spam or junk folder.";

    /**
     * Footer script that appends the spam hint to WHMCS's verification banner.
     *
     * The banner is `.verification-banner.email-verification` in WHMCS's stock
     * theme and the ones built on it (lagom2 included); the hint goes onto the
     * text node holding the sentence, so the Resend button and the close control
     * are untouched. Matching the exact English sentence is the language guard:
     * anything else — a translation, a lang/overrides/ rewrite — is left as it is.
     */
    public static function spamHintScript(bool $hideResend = false): string
    {
        $sentence = json_encode(self::WHMCS_VERIFY_BANNER, JSON_THROW_ON_ERROR);
        $hint = json_encode(self::SPAM_HINT, JSON_THROW_ON_ERROR);

        // a held client's resend is the gate page's own, which has its limits; WHMCS's banner
        // button posts to a route the gate holds, so it would only fail
        $hide = $hideResend
            ? 'var r=b.querySelectorAll("#btnResendVerificationEmail,.btn-resend-verify-email");'
                . 'for(var i=0;i<r.length;i++){r[i].style.display="none";}'
            : '';

        return '<script>(function(){'
            . 'var b=document.querySelector(".verification-banner.email-verification");if(!b)return;' . $hide
            . 'var w=document.createTreeWalker(b,NodeFilter.SHOW_TEXT),n;'
            . 'while((n=w.nextNode())){if(n.nodeValue.indexOf(' . $sentence . ')!==-1){'
            . 'n.nodeValue=n.nodeValue.replace(' . $sentence . ',' . $sentence . '+' . $hint . ');return;}}'
            . '})();</script>';
    }

    /**
     * Whether the page being requested is reachable while gated.
     *
     * Besides the always-open set, this module's own gate page is allowed (it is
     * where we redirect TO), and so is vpnhoodiap's — that addon runs its own
     * per-account verification gate, and shutting its pages would strand app-store
     * buyers on a page they cannot leave.
     *
     * Both are read from what WHMCS actually serves, never from text anywhere in the
     * URL: an addon's page is index.php?m=<addon> itself, and the mailed link is
     * WHMCS's own /user/verify route. Any other page that merely carries
     * m=vpnhoodverify or "/user/verify" in its query string stays gated:
     * viewinvoice.php?id=N&m=vpnhoodverify is the invoice page, Pay button and all.
     */
    public static function pageAllowed(string $filename, array $settings): bool
    {
        if (in_array($filename, self::ALWAYS_ALLOWED, true)) {
            return true;
        }

        if (in_array($filename, $settings['extraPages'], true)) {
            return true;
        }

        $route = self::frontControllerRoute();
        if ($route === null) {
            return false;
        }

        // with a route, index.php serves that route, not the addon m= names
        $module = $_GET['m'] ?? '';
        if ($route === '' && $module === self::MODULE) {
            return true;
        }
        // vpnhoodiap's own gate page alone (no action, or verify-email), its action read as that addon reads it:
        // never its codes or its deletion page
        $action = $_REQUEST['action'] ?? '';
        if ($route === '' && $module === 'vpnhoodiap' && is_string($action) && in_array($action, ['', 'verify-email'], true)) {
            return true;
        }

        return self::isVerifyRoute($route);
    }

    /** WHMCS's own verification link: /user/verify/<token>, one token and nothing after it. */
    private static function isVerifyRoute(string $route): bool
    {
        return preg_match('~^/user/verify/[A-Za-z0-9_-]+$~', $route) === 1;
    }

    /**
     * The route WHMCS's front controller serves for this request: '' for index.php
     * itself, '/user/verify/<token>' for each of the three URL styles WHMCS offers
     * (index.php?rp=/user/verify/<token>, index.php/user/verify/<token> and
     * /user/verify/<token>), or null when another script serves the request
     * (viewinvoice.php, clientarea.php, a module's own file), whatever its URL says,
     * and when the request names two different routes, one in its path and another
     * in rp: which of them WHMCS serves is not ours to guess, so the gate stays
     * shut (a mailed link never carries both).
     */
    private static function frontControllerRoute(): ?string
    {
        if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'index.php') {
            return null;
        }

        $rp = $_GET['rp'] ?? '';
        if (!is_string($rp)) {
            return null;
        }
        // rp=/ names the root route: a route all the same, never "no route"
        $rp = $rp === '' ? '' : (rtrim($rp, '/') ?: '/');

        // the path alone, without the site's own folder and the script's name
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $folder = rtrim((string) parse_url(self::systemUrl(), PHP_URL_PATH), '/');
        if ($folder !== '' && str_starts_with($path, $folder . '/')) {
            $path = substr($path, strlen($folder));
        }
        if (str_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php'));
        }
        $path = rtrim($path, '/');

        if ($rp !== '' && $path !== '' && $rp !== $path) {
            return null;
        }

        return $rp !== '' ? $rp : $path;
    }
}
