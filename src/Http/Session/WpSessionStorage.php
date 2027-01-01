<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Session;

use Closure;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Middag\Framework\Http\Session\HostSessionInactiveException;
use Middag\Framework\Http\Session\HostSessionOwnedException;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Exception\WpSessionPayloadException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Support\GlobalsSupport;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Throwable;
use WeakReference;
use WP_Session_Tokens;
use wpdb;

/**
 * The session of one plugin on WordPress, with no PHP session (WP-013).
 *
 * A logged-in user's record is one user meta row keyed by the component and
 * the WordPress session token; an anonymous visitor's record is one transient
 * keyed by the component and the id of a signed cookie ({@see WpSessionCookie}).
 * The bags are kept in an array that `start()` fills and `save()` drains, as
 * Symfony's `MockArraySessionStorage` does; nothing here reaches
 * `session_start()`.
 *
 * - {@see self::hostSessionActive()} answers from WordPress: no main request,
 *   the CLI, WP-Cron, an Action Scheduler run, a request the authenticator
 *   calls stateless and a logged-in token WordPress does not know are closed.
 * - The id belongs to WordPress: `regenerate()`, `setId()` and `setName()`
 *   throw {@see HostSessionOwnedException}; the login and logout hooks rotate
 *   it ({@see WpSessionHooks}).
 * - `save()` writes only when the bags changed since `start()` or, for an
 *   anonymous record, when less than half of its idle lifetime is left. The
 *   record is JSON, never PHP serialization, and has a size limit.
 * - A record that the store did not write or delete is an error in the log, and
 *   `save()` does not throw for it. An anonymous visitor who emptied the session
 *   leaves that record, and one who changed it goes on with another one, with a
 *   new cookie. When the other one is refused too, only the change is lost.
 * - The storage follows the main request of the plugin's stack: when it
 *   changes, the next use loads the record of the new request.
 *
 * @api
 */
final class WpSessionStorage implements HostSessionStorage
{
    /** The record format version. */
    public const int VERSION = 1;

    /** The prefix of a logged-in user meta key; `<c>_<t>` follows. */
    public const string META_PREFIX = '_middaglib_session_';

    /** The prefix of an anonymous transient name; `<c>_<i>` follows. */
    public const string TRANSIENT_PREFIX = 'middaglib_s';

    /** How many ids are tried for a name after the one that is held: each costs a hash, and no statement. */
    private const int IDS_TRIED = 1000;

    private const string KIND_USER = 'user';

    private const string KIND_ANONYMOUS = 'anonymous';

    /** @var array<string, SessionBagInterface> */
    private array $bags = [];

    private readonly MetadataBag $metadataBag;

    private readonly WpSessionCookie $cookie;

    /** @var array<string, mixed> the bags' data, by storage key; the bags hold references into it */
    private array $data = [];

    private bool $started = false;

    /** @var null|WeakReference<Request> the main request the loaded state belongs to */
    private ?WeakReference $boundTo = null;

    /** @var null|array{kind: string, user: int, token: string, tokenExpires: int, id: string, fresh: bool} */
    private ?array $identity = null;

    /** Whether a record was read for the identity. */
    private bool $recordExists = false;

    private int $created = 0;

    private int $expires = 0;

    private string $fingerprint = '';

    private ?Cookie $pendingCookie = null;

    /** The anonymous id this process issued a cookie for; a later handling of the same visitor reuses it. */
    private ?string $issuedId = null;

    /** @var array<string, bool> the anonymous ids that this process reads no more; true when a login ended it, and false when the store did not change its record */
    private array $left = [];

    private readonly Closure $headersSent;

    private readonly Closure $sendHeader;

    /**
     * @param HostComponentContextInterface $component                the plugin
     * @param RequestStack                  $requests                 the plugin's request stack
     * @param WpAuthenticator               $authenticator            the one object that says which request is stateless
     * @param LoggerInterface               $logger                   hears of a record that the store did not write or delete
     * @param int                           $anonymousIdleTtl         seconds an anonymous record lives after its last write
     * @param int                           $anonymousMaxLifetime     seconds an anonymous record lives at most
     * @param int                           $maxPayloadBytes          the size limit of a record
     * @param int                           $maxAnonymousPayloadBytes the smaller limit of an anonymous record
     * @param null|string                   $sapi                     the SAPI name; `PHP_SAPI` when null; @internal test seam
     * @param null|Closure(): bool          $headersSent              probe of `headers_sent()`; @internal test seam
     * @param null|Closure(string): void    $sendHeader               sends one `Set-Cookie` line; @internal test seam
     *
     * `$sapi`, `$headersSent` and `$sendHeader` are test seams outside the
     * compatibility promise: they may be renamed, reordered or removed in a
     * MINOR. A plugin leaves them at their defaults.
     */
    public function __construct(
        private readonly HostComponentContextInterface $component,
        private readonly RequestStack $requests,
        private readonly WpAuthenticator $authenticator,
        private readonly LoggerInterface $logger,
        private readonly int $anonymousIdleTtl = 7200,
        private readonly int $anonymousMaxLifetime = 43200,
        private readonly int $maxPayloadBytes = 65536,
        private readonly int $maxAnonymousPayloadBytes = 8192,
        private readonly ?string $sapi = null,
        ?Closure $headersSent = null,
        ?Closure $sendHeader = null,
    ) {
        if ($anonymousIdleTtl < 60 || $anonymousMaxLifetime < $anonymousIdleTtl) {
            throw new InvalidArgumentException('The anonymous idle lifetime is at least 60 seconds and not longer than the maximum lifetime.');
        }

        if ($maxPayloadBytes < 1024 || $maxAnonymousPayloadBytes < 1024) {
            throw new InvalidArgumentException('A session size limit is at least 1024 bytes.');
        }

        $this->metadataBag = new MetadataBag();
        $this->cookie = new WpSessionCookie(self::componentHash($component->componentName()));
        $this->headersSent = $headersSent ?? static fn (): bool => headers_sent();
        $this->sendHeader = $sendHeader ?? static function (string $line): void {
            header('Set-Cookie: ' . $line, false);
        };
    }

    /**
     * The storage key of one bag of a plugin: `_middaglib_<component>_<bag>`.
     *
     * @param string $bag `attributes` or `flashes`
     */
    public static function bagKey(string $component, string $bag): string
    {
        return '_middaglib_' . $component . '_' . $bag;
    }

    /**
     * The component's share of every key: the first 8 hex characters of its sha256.
     */
    public static function componentHash(string $component): string
    {
        return substr(hash('sha256', $component), 0, 8);
    }

    /**
     * The user meta key of a logged-in record; the token is hashed, never stored.
     * User meta belongs to the network, so the site is part of the key: on a
     * multisite each site of the network has its own record of the login.
     *
     * @param null|int $blogId the site, the current one when null
     */
    public static function metaKey(string $component, string $token, ?int $blogId = null): string
    {
        $blogId ??= \function_exists('get_current_blog_id') ? get_current_blog_id() : 1;

        return self::META_PREFIX . self::componentHash($component) . '_' . substr(hash('sha256', $component . "\0" . $blogId . "\0" . $token), 0, 32);
    }

    /**
     * The transient name of an anonymous record; the cookie id is hashed, never stored.
     */
    public static function transientName(string $component, string $id): string
    {
        return self::TRANSIENT_PREFIX . self::componentHash($component) . '_' . substr(hash('sha256', $component . "\0" . $id), 0, 40);
    }

    public function hostSessionActive(): bool
    {
        $request = $this->requests->getMainRequest();

        if (!$request instanceof Request) {
            return false;
        }

        if (\in_array($this->sapi ?? \PHP_SAPI, ['cli', 'phpdbg'], true) || wp_doing_cron() || doing_action('action_scheduler_run_queue')) {
            return false;
        }

        if ($this->authenticator->isStateless($request)) {
            return false;
        }

        $userId = get_current_user_id();

        return $userId <= 0 || $this->tokenExpiry($userId, wp_get_session_token()) !== null;
    }

    public function supportsRegenerate(): bool
    {
        return false;
    }

    public function supportsSave(): bool
    {
        return true;
    }

    /**
     * @throws HostSessionInactiveException while the host session is closed, or
     *                                      for a new anonymous session once headers are sent
     */
    public function start(): bool
    {
        $this->follow();

        if ($this->started) {
            return true;
        }

        $request = $this->requests->getMainRequest();

        if (!$request instanceof Request || !$this->hostSessionActive()) {
            throw new HostSessionInactiveException('WordPress has no session for this request (no request, the CLI, cron, a stateless request or an ended login); nothing may be written to it.');
        }

        $this->identity ??= $this->resolveIdentity($request);

        if ($this->identity['kind'] === self::KIND_ANONYMOUS && $this->identity['fresh'] && ($this->headersSent)()) {
            throw new HostSessionInactiveException('Headers were already sent, so the cookie of a new anonymous session could never leave; start the session before any output.');
        }

        $this->load();
        $this->started = true;

        return true;
    }

    public function isStarted(): bool
    {
        $this->follow();

        return $this->started;
    }

    /**
     * The record key: opaque, never the cookie value or the WordPress token;
     * empty before the session starts.
     */
    public function getId(): string
    {
        $this->follow();

        if ($this->identity === null) {
            return '';
        }

        return $this->identity['kind'] === self::KIND_USER
            ? self::metaKey($this->component->componentName(), $this->identity['token'])
            : self::transientName($this->component->componentName(), $this->identity['id']);
    }

    /**
     * @throws HostSessionOwnedException always: WordPress owns the session id
     */
    public function setId(string $id): void
    {
        throw new HostSessionOwnedException('WordPress owns the session id; it rotates with the login, never from here.');
    }

    /**
     * The cookie that identifies the session of this request: WordPress's
     * logged-in cookie for a logged-in user, the anonymous cookie otherwise.
     */
    public function getName(): string
    {
        if (get_current_user_id() > 0 && \defined('LOGGED_IN_COOKIE') && \is_string(LOGGED_IN_COOKIE)) {
            return LOGGED_IN_COOKIE;
        }

        return $this->cookie->name();
    }

    /**
     * @throws HostSessionOwnedException always: the cookie names are WordPress's and the library's
     */
    public function setName(string $name): void
    {
        throw new HostSessionOwnedException('The session cookie name belongs to WordPress and the library; it cannot be changed.');
    }

    /**
     * @throws HostSessionOwnedException always: the id rotates with the WordPress login
     */
    public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
    {
        throw new HostSessionOwnedException('WordPress owns the session id; it rotates with the login, never from here. Call Session::clear() to empty the session.');
    }

    /**
     * Persists the bags when they changed, or when an anonymous record needs
     * its idle lifetime slid; deletes the record when the bags are empty. A
     * request that only read writes nothing.
     *
     * It does not throw when the store refuses: the page is ready by then. The
     * log has the cause.
     *
     * @throws WpSessionPayloadException for a value JSON cannot carry or a record over the limit; nothing is written
     */
    public function save(): void
    {
        $this->follow();

        if (!$this->started || $this->identity === null) {
            return;
        }

        $this->started = false;

        // A login or a logout in this request ended the identity the record
        // was loaded for: its data does not cross into the new one.
        if (!$this->identityIsCurrent()) {
            $this->discard();

            return;
        }

        $fingerprint = $this->fingerprintOf();
        $slide = $this->identity['kind'] === self::KIND_ANONYMOUS && $this->recordExists && $this->expires - time() < intdiv($this->anonymousIdleTtl, 2);

        if ($fingerprint === $this->fingerprint && !$slide) {
            return;
        }

        if (!$this->holdsData()) {
            if ($this->recordExists && !$this->deleteRecord()) {
                $other = $this->otherIdentity();

                if ($other !== null) {
                    $this->leaveTheRecordFor($other);
                    $this->pendingCookie = $this->cookie->expired();
                }
            }

            $this->fingerprint = $fingerprint;

            return;
        }

        $this->write($fingerprint !== $this->fingerprint);
        $this->fingerprint = $fingerprint;
    }

    /**
     * Empties the bags; the next `save()` deletes the record.
     */
    public function clear(): void
    {
        foreach ($this->bags as $bag) {
            $bag->clear();
        }

        $this->data = [];

        if ($this->started) {
            $this->initializeBags();
        }
    }

    /**
     * @throws HostSessionInactiveException while the host session is closed
     */
    public function getBag(string $name): SessionBagInterface
    {
        $this->follow();

        if (!isset($this->bags[$name])) {
            throw new InvalidArgumentException(sprintf('The SessionBagInterface "%s" is not registered.', $name));
        }

        if (!$this->hostSessionActive()) {
            throw new HostSessionInactiveException('WordPress has no session for this request; the bag cannot be read or written.');
        }

        if (!$this->started) {
            $this->start();
        }

        return $this->bags[$name];
    }

    public function registerBag(SessionBagInterface $bag): void
    {
        if ($this->started) {
            throw new LogicException('Cannot register a bag when the session is already started.');
        }

        $this->bags[$bag->getName()] = $bag;
    }

    public function getMetadataBag(): MetadataBag
    {
        return $this->metadataBag;
    }

    /**
     * The anonymous cookie the last `save()` asks the response to carry, once.
     *
     * @internal read by {@see WpSessionResponseListener}
     */
    public function pendingCookie(): ?Cookie
    {
        $cookie = $this->pendingCookie;
        $this->pendingCookie = null;

        return $cookie;
    }

    /**
     * Sends one cookie with `header()` when headers are not sent yet: the
     * response of a sub-request is never emitted.
     *
     * @internal used by {@see WpSessionResponseListener}
     */
    public function sendCookie(Cookie $cookie): bool
    {
        if (($this->headersSent)()) {
            return false;
        }

        ($this->sendHeader)((string) $cookie);

        return true;
    }

    /**
     * At a login: the record of the visitor is deleted, the anonymous cookie is
     * expired, and the state of this request forgets the anonymous identity. A
     * record that the store kept is an error in the log, and the login goes on.
     *
     * @internal hooked on `wp_login` and `set_logged_in_cookie` by {@see WpSessionHooks}
     */
    public function endAnonymous(): void
    {
        foreach ([$this->cookie->idOfTheBrowser(), $this->issuedId] as $id) {
            // One login runs both hooks: a row that is held is waited for only once.
            if ($id === null || ($this->left[$id] ?? false)) {
                continue;
            }

            $this->left[$id] = true;

            try {
                $this->deleteOfVisitor($id);
            } catch (Throwable $failure) {
                $this->refused('The session of a visitor was not deleted.', $failure);
            }
        }

        if ($this->identity !== null && $this->identity['kind'] === self::KIND_ANONYMOUS) {
            $this->discard();
        }

        $this->issuedId = null;
        $this->pendingCookie = null;
        $this->sendCookie($this->cookie->expired());
    }

    /**
     * At a logout: deletes the row of the session that ended.
     *
     * @internal hooked on `wp_logout` by {@see WpSessionHooks}
     */
    public function destroyLoggedIn(int $userId, string $token): void
    {
        if ($userId <= 0 || $token === '') {
            return;
        }

        $this->deleteOfUser($userId, $token);

        if ($this->identity !== null && $this->identity['kind'] === self::KIND_USER && $this->identity['token'] === $token) {
            $this->discard();
        }
    }

    /**
     * Forgets the loaded state when the plugin's main request changed.
     */
    private function follow(): void
    {
        $request = $this->requests->getMainRequest();
        $bound = $this->boundTo?->get();

        if ($request === $bound && ($request instanceof Request || !$this->boundTo instanceof WeakReference)) {
            return;
        }

        $this->discard();
        $this->boundTo = $request instanceof Request ? WeakReference::create($request) : null;
    }

    private function discard(): void
    {
        $this->started = false;
        $this->identity = null;
        $this->data = [];
        $this->recordExists = false;
        $this->fingerprint = '';
        $this->pendingCookie = null;
    }

    /**
     * @return array{kind: string, user: int, token: string, tokenExpires: int, id: string, fresh: bool}
     */
    private function resolveIdentity(Request $request): array
    {
        $userId = get_current_user_id();

        // The logged-in token is preferred: a surviving anonymous cookie is
        // never read for a logged-in request.
        if ($userId > 0) {
            $token = wp_get_session_token();
            $expires = $this->tokenExpiry($userId, $token);

            if ($expires === null) {
                throw new HostSessionInactiveException('WordPress does not know the session token of this login; nothing may be written to it.');
            }

            return ['kind' => self::KIND_USER, 'user' => $userId, 'token' => $token, 'tokenExpires' => $expires, 'id' => '', 'fresh' => false];
        }

        $value = $request->cookies->all()[$this->cookie->name()] ?? null;
        $id = \is_string($value) ? $this->cookie->verify($value) : null;

        if ($id !== null && !isset($this->left[$id])) {
            return ['kind' => self::KIND_ANONYMOUS, 'user' => 0, 'token' => '', 'tokenExpires' => 0, 'id' => $id, 'fresh' => false];
        }

        if ($this->issuedId !== null) {
            return ['kind' => self::KIND_ANONYMOUS, 'user' => 0, 'token' => '', 'tokenExpires' => 0, 'id' => $this->issuedId, 'fresh' => false];
        }

        return ['kind' => self::KIND_ANONYMOUS, 'user' => 0, 'token' => '', 'tokenExpires' => 0, 'id' => $this->cookie->issue(), 'fresh' => true];
    }

    /**
     * The expiry of a token WordPress knows for the user; null otherwise.
     */
    private function tokenExpiry(int $userId, string $token): ?int
    {
        if ($token === '') {
            return null;
        }

        $session = WP_Session_Tokens::get_instance($userId)->get($token);

        if (!\is_array($session)) {
            return null;
        }

        $expiration = $session['expiration'] ?? null;

        return \is_int($expiration) && $expiration > time() ? $expiration : null;
    }

    private function identityIsCurrent(): bool
    {
        if ($this->identity === null) {
            return false;
        }

        $userId = get_current_user_id();

        if ($this->identity['kind'] === self::KIND_ANONYMOUS) {
            return $userId <= 0;
        }

        return $userId === $this->identity['user'] && $this->tokenExpiry($userId, $this->identity['token']) !== null;
    }

    private function load(): void
    {
        $identity = $this->identity ?? throw new LogicException('The identity is resolved before the record loads.');
        $now = time();

        if ($identity['kind'] === self::KIND_USER) {
            $key = self::metaKey($this->component->componentName(), $identity['token']);
            $record = $this->decode(get_user_meta($identity['user'], $key, true));

            if ($record !== null && $record['exp'] <= $now) {
                delete_user_meta($identity['user'], $key);
                $record = null;
            }
        } else {
            $name = self::transientName($this->component->componentName(), $identity['id']);
            $record = $this->decode(get_transient($name));

            // The absolute lifetime: an old record is dropped whatever its
            // idle time, and the visitor gets a new id.
            if ($record !== null && ($record['created'] + $this->anonymousMaxLifetime <= $now || $record['exp'] <= $now)) {
                delete_transient($name);
                $record = null;

                if (!$identity['fresh']) {
                    $this->identity = ['kind' => self::KIND_ANONYMOUS, 'user' => 0, 'token' => '', 'tokenExpires' => 0, 'id' => $this->cookie->issue(), 'fresh' => true];
                    $this->issuedId = null;
                }
            }
        }

        $this->recordExists = $record !== null;
        $this->created = $record['created'] ?? $now;
        $this->expires = $record['exp'] ?? 0;
        $this->data = $record['data'] ?? [];
        // The fingerprint of what the store holds, taken before the bags
        // initialize: a bag that changes its data on load (the rotation of
        // AutoExpireFlashBag) is a change to write.
        $this->fingerprint = $this->fingerprintOf();
        $this->initializeBags();
    }

    private function initializeBags(): void
    {
        foreach ([...array_values($this->bags), $this->metadataBag] as $bag) {
            $key = $bag->getStorageKey();
            $this->data[$key] = isset($this->data[$key]) && \is_array($this->data[$key]) ? $this->data[$key] : [];
            $bag->initialize($this->data[$key]);
        }
    }

    /**
     * @return null|array{created: int, exp: int, data: array<string, mixed>}
     */
    private function decode(mixed $raw): ?array
    {
        if (!\is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $record = json_decode($raw, true, 64, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!\is_array($record) || ($record['v'] ?? null) !== self::VERSION || !\is_int($record['exp'] ?? null) || !\is_int($record['created'] ?? null) || !\is_array($record['data'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $record['data'];

        return ['created' => $record['created'], 'exp' => $record['exp'], 'data' => $data];
    }

    /**
     * The data of the bags, without the metadata bag, whose timestamps change
     * on every start.
     *
     * @return array<string, mixed>
     */
    private function bagData(): array
    {
        $data = $this->data;
        unset($data[$this->metadataBag->getStorageKey()]);

        return $data;
    }

    private function holdsData(): bool
    {
        foreach ($this->bagData() as $value) {
            if ($value !== [] && $value !== null) {
                return true;
            }
        }

        return false;
    }

    private function fingerprintOf(): string
    {
        return hash('sha256', (string) json_encode($this->bagData(), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param bool $changed whether the data is other than what the store holds, and not only its lifetime
     *
     * @throws WpSessionPayloadException
     */
    private function write(bool $changed): void
    {
        $identity = $this->identity ?? throw new LogicException('The identity is resolved before the record is written.');
        $anonymous = $identity['kind'] === self::KIND_ANONYMOUS;
        $now = time();
        $expires = $anonymous ? min($now + $this->anonymousIdleTtl, $this->created + $this->anonymousMaxLifetime) : $identity['tokenExpires'];

        self::assertEncodable($this->data);

        try {
            $json = json_encode(['v' => self::VERSION, 'exp' => $expires, 'created' => $this->created, 'data' => $this->data], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException $jsonException) {
            throw WpSessionPayloadException::notEncodable($jsonException->getMessage());
        }

        $limit = $anonymous ? min($this->maxPayloadBytes, $this->maxAnonymousPayloadBytes) : $this->maxPayloadBytes;

        if (\strlen($json) > $limit) {
            throw WpSessionPayloadException::tooLarge(\strlen($json), $limit);
        }

        if (!$anonymous) {
            $this->recordExists = $this->writeOfUser($identity['user'], $identity['token'], $json) || $this->recordExists;

            return;
        }

        $lifetime = max(1, $expires - $now);

        if (!$this->writeOfVisitor($identity['id'], $json, $lifetime)) {
            // What is there is still right when only its lifetime would change.
            $other = $changed ? $this->otherIdentity() : null;

            // With no other record, the one of before is all that the visitor has.
            if ($other === null || !$this->writeOfVisitor($other['id'], $json, $lifetime)) {
                return;
            }

            $this->leaveTheRecordFor($other);
            $identity = $other;
        }

        $this->recordExists = true;
        $this->expires = $expires;

        if ($identity['fresh']) {
            $this->pendingCookie = $this->cookie->cookie($identity['id']);
            $this->issuedId = $identity['id'];
            $this->identity = ['fresh' => false] + $identity;
        }
    }

    private function writeOfUser(int $userId, string $token, string $json): bool
    {
        $key = self::metaKey($this->component->componentName(), $token);

        if (update_user_meta($userId, $key, wp_slash($json)) !== false) {
            return true;
        }

        $cause = $this->causeOfTheDatabase();

        // WordPress answers false also for a value that is the same.
        return get_user_meta($userId, $key, true) === $json || $this->refused('The session of a logged-in person was not saved.', $cause);
    }

    private function writeOfVisitor(string $id, string $json, int $lifetime): bool
    {
        $name = self::transientName($this->component->componentName(), $id);

        if (set_transient($name, $json, $lifetime)) {
            return true;
        }

        $cause = $this->causeOfTheTransient();

        return get_transient($name) === $json || $this->refused('The session of a visitor was not saved.', $cause);
    }

    /**
     * Whether the record is gone.
     */
    private function deleteRecord(): bool
    {
        $identity = $this->identity ?? throw new LogicException('The identity is resolved before the record is deleted.');

        if ($identity['kind'] === self::KIND_USER) {
            $deleted = $this->deleteOfUser($identity['user'], $identity['token']);
        } else {
            $deleted = $this->deleteOfVisitor($identity['id']);
        }

        $this->recordExists = !$deleted;

        return $deleted;
    }

    private function deleteOfUser(int $userId, string $token): bool
    {
        if (delete_user_meta($userId, self::metaKey($this->component->componentName(), $token))) {
            return true;
        }

        // WordPress answers false also for a row that is not there.
        $cause = $this->causeOfTheDatabase();

        return !$cause instanceof Throwable || $this->refused('The session of a logged-in person was not deleted.', $cause);
    }

    private function deleteOfVisitor(string $id): bool
    {
        if (delete_transient(self::transientName($this->component->componentName(), $id))) {
            return true;
        }

        $cause = $this->causeOfTheTransient();

        // An object cache answers false also for a record that is gone, such as after
        // another request of the visitor. One that takes an empty record has no data left.
        if (wp_using_ext_object_cache() && set_transient(self::transientName($this->component->componentName(), $id), '', 1)) {
            return true;
        }

        return !$cause instanceof Throwable || $this->refused('The session of a visitor was not deleted.', $cause);
    }

    /**
     * The identity that an anonymous visitor goes on with when the store did not
     * change the record of this one.
     *
     * A logged-in person has the id of the login, and a cookie does not leave
     * after the headers: then the record stays, and the log is what there is.
     *
     * @return null|array{kind: string, user: int, token: string, tokenExpires: int, id: string, fresh: bool}
     */
    private function otherIdentity(): ?array
    {
        $held = $this->identity;

        if ($held === null || $held['kind'] !== self::KIND_ANONYMOUS || $held['fresh'] || ($this->headersSent)()) {
            return null;
        }

        return ['kind' => self::KIND_ANONYMOUS, 'user' => 0, 'token' => '', 'tokenExpires' => 0, 'id' => $this->idAfter($held['id']), 'fresh' => true];
    }

    /**
     * @param array{kind: string, user: int, token: string, tokenExpires: int, id: string, fresh: bool} $other
     */
    private function leaveTheRecordFor(array $other): void
    {
        if ($this->identity !== null) {
            $this->left[$this->identity['id']] = false;
        }

        $this->identity = $other;
        $this->issuedId = null;
        $this->recordExists = false;
    }

    /**
     * A new id whose record comes after the one of `$id` in the index of the names.
     * Who holds a row may also hold the room just before it, and a new row there
     * would be refused too, after one more wait. It is less likely after it, and
     * not impossible: the row that comes next may be held too.
     *
     * Each id is 160 bits of `random_bytes()`, and keeps them all: the order is the
     * one of the sha256 in the name, and no part of the id says it. To choose among
     * ids takes 1.44 bits on average from what a guess has to find, and never more
     * than 10.
     */
    private function idAfter(string $id): string
    {
        $component = $this->component->componentName();
        $held = self::transientName($component, $id);
        $tries = 0;

        do {
            $new = $this->cookie->issue();
        } while (strcmp(self::transientName($component, $new), $held) < 0 && ++$tries < self::IDS_TRIED);

        return $new;
    }

    /**
     * @return false always, the answer of who was refused
     */
    private function refused(string $what, ?Throwable $cause): bool
    {
        $this->logger->error($what, $cause instanceof Throwable ? ['exception' => $cause] : []);

        return false;
    }

    private function causeOfTheTransient(): ?Throwable
    {
        return wp_using_ext_object_cache() ? new WordPressAdapterException('The object cache does not answer, or refused the record.') : $this->causeOfTheDatabase();
    }

    private function causeOfTheDatabase(): ?Throwable
    {
        $wpdb = GlobalsSupport::wpdb();

        return $wpdb instanceof wpdb ? WpDatabaseError::cause($wpdb) : null;
    }

    /**
     * Refuses what JSON would change on the way back: an object, a resource.
     *
     * @throws WpSessionPayloadException
     */
    private static function assertEncodable(mixed $value, string $path = 'session'): void
    {
        if (\is_object($value)) {
            throw WpSessionPayloadException::notEncodable(sprintf('an object of %s at %s', $value::class, $path));
        }

        if (\is_resource($value) || get_debug_type($value) === 'resource (closed)') {
            throw WpSessionPayloadException::notEncodable(sprintf('a resource at %s', $path));
        }

        if (\is_array($value)) {
            foreach ($value as $key => $item) {
                self::assertEncodable($item, $path . '.' . $key);
            }
        }
    }
}
