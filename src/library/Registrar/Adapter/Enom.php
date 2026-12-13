<?php

declare(strict_types=1);

/**
 * Enom (Tucows / OpenSRS) reseller registrar adapter — HTTP POST to interface.asp.
 *
 * Copy into your FOSSBilling install as:
 *   src/library/Registrar/Adapter/Enom.php
 * Class name must be {@see Registrar_Adapter_Enom} (file Enom.php).
 *
 * Enom’s default reply is key=value text (often preceded by `;URL Interface` comments).
 * This adapter accepts the documented text, XML and HTML replies. A JSON reply is
 * refused: Enom does not document it, and its booleans would bypass the text checks.
 * Admin test: GetBalance.
 *
 * @see https://www.enom.com/API/docs/
 */
class Registrar_Adapter_Enom extends Registrar_AdapterAbstract
{
    public const ADAPTER_BUILD = '2026-12-13-enom-1.0.12-ssl-csr-approver';

    /** @var list<string> */
    private const WRITE_COMMANDS = ['Purchase', 'Extend', 'TP_CreateOrder', 'ModifyNS'];

    /**
     * Read-only commands whose replies hold no secret. Only these log a body snippet when the
     * reply is unexpected; every other command logs its status, size and the reason.
     *
     * @var list<string>
     */
    private const SNIPPET_COMMANDS = [
        'GetBalance',
        'Check',
        'PE_GetRetailPricing',
        'PE_GetProductPrice',
        'CertGetCerts',
        'CertGetCertDetail',
        'CertGetApproverEmail',
        'CertParseCSR',
    ];

    /** RRPCode values that mean a write was accepted: 200 done, 1300 queued. */
    private const WRITE_OK_CODES = ['200', '1300'];

    /**
     * TP_GetDetailsByDomain StatusID values of a transfer order that is open or done.
     * Every other documented value is a cancellation.
     *
     * @see https://api.enom.com/docs/tp_getdetailsbydomain
     */
    private const TRANSFER_OPEN_STATUSES = ['0', '5', '9', '10', '11', '12', '13', '14', '28', '29', '35', '100'];

    private const PAID_RECORD_VERSION = 2;

    /** A record older than this is never reconciled automatically. */
    private const PAID_RECORD_MAX_AGE = 30 * 86400;

    /**
     * A renewal Enom confirmed is kept until FOSSBilling has recorded it. Without
     * confirmRenewalRecorded(), it counts as recorded once the host shows the new expiry
     * and this much time has passed since Enom confirmed it.
     */
    private const RENEWAL_RECORDED_AFTER = 30 * 86400;

    public const MSG_PAID_RECORD_FAILED = 'The paid-order record could not be read or saved, so :command was not sent. Check that the FOSSBilling data folder is writable.';

    public const MSG_PAID_NOT_CONFIRMED = 'Enom did not confirm :command for :domain. It was not sent again and needs manual reconciliation in the Enom account.';

    public const MSG_PAID_PENDING = 'An earlier :command for :domain is not confirmed. It was not sent again and needs manual reconciliation in the Enom account.';

    public const MSG_RENEW_NOT_RECORDED = 'Enom already renewed :domain for an earlier payment, and FOSSBilling has not recorded that renewal as complete. Extend was not sent again and needs manual reconciliation of the invoice and the order.';

    public const MSG_RENEW_NO_EXPIRY = 'The current expiry date of :domain could not be read from Enom, so the renewal was not sent.';

    public const MSG_NOT_AVAILABLE = 'Enom reports that :domain cannot be ordered this way, so the order was not sent.';

    public const MSG_EPP_UNLOCK_FIRST = 'The domain is locked. Unlock it before requesting the transfer (auth) code.';

    public const MSG_IRTP_ACK_REQUIRED = 'Changing the registrant name, organisation, or email can lock transfers for 60 days. Confirm you understand before saving.';

    public const MSG_CONTACT_PHONE_INVALID = 'The phone number must use international format (+country.number) with a valid country code.';

    public const IRTP_WARNING_CODE = 3011;

    public const EPP_LOCKED_CODE = 3012;

    public const MSG_EPP_EMAILED = 'The transfer code has been emailed to the domain owner\'s email address.';

    /** Success-style response for APIs when {@see https://api.enom.com/docs/synchauthinfo SynchAuthInfo} emails the code. */
    public const EPP_EMAILED_CODE = 3013;

    public const RAA_STATUS_VERIFIED = 'Verified';

    public const RAA_STATUS_PENDING = 'Pending verification';

    public const RAA_STATUS_SUSPENDED = 'Suspended';

    public const RAA_STATUS_UNKNOWN = 'Unknown';

    /**
     * PE_GetProductPrice product types for one year of a domain.
     * 10 registration, 16 renewal, 19 transfer.
     *
     * @var list<int>
     */
    private const DOMAIN_PRODUCT_TYPES = [10, 16, 19];

    public const PREMIUM_ERROR_CODE = 3005;

    /**
     * Sent only for countries that have no postal-code system.
     * The exact string still has to be confirmed on the Enom OTE account before release.
     */
    public const POSTAL_CODE_NONE = '00000';

    /**
     * AE and HK have no postal codes. QA is included because many client profiles have none.
     * IE is not included: Ireland uses Eircode.
     *
     * @var list<string>
     */
    private const NO_POSTAL_CODE_COUNTRIES = ['AE', 'HK', 'QA'];

    private const URL_PRODUCTION = 'https://reseller.enom.com/interface.asp';

    private const URL_TEST = 'https://resellertest.enom.com/interface.asp';

    /**
     * Tests point this at a temp file. Live installs use PATH_DATA when it exists.
     */
    public string $pendingFile = '';

    /** How long a paid command waits for another one to release the record. */
    public float $pendingLockSeconds = 10.0;

    /** @var (\Closure(): int)|null Tests set a fixed clock. Live installs use time(). */
    public ?\Closure $clock = null;

    /** Why the last request failed: transport, reply (unreadable or contradictory), or api (Enom ErrCount above 0). */
    private string $lastFailure = '';

    /** @var list<string> Token and auth codes sent in this session, removed from every log line and error. */
    private array $sentSecrets = [];

    /** @var array<string, mixed> */
    private array $config = [
        'uid' => '',
        'pw' => '',
        'api_token' => '',
        'sandbox' => false,
        'end_user_ip' => '',
        'premium_contact_url' => '',
    ];

    /** Set true only after the client acknowledged the ICANN IRTP warning. */
    public bool $contactsIrtpAcknowledged = false;

    /** When true, sends IRTPOptOut=True on registrant contact updates where Enom allows it. */
    public bool $contactsIrtpOptOut = false;

    /** @var object|null Test double. Production uses the parent HTTP client. */
    private ?\Symfony\Contracts\HttpClient\HttpClientInterface $httpClientOverride = null;

    /** @var array{http_status?: int, content_type?: string, parsed_as?: string, body_snippet?: string} */
    private array $lastHttpMeta = [];

    public function __construct($options)
    {
        if (isset($options['uid']) && is_string($options['uid']) && strlen(trim($options['uid'])) > 0) {
            $this->config['uid'] = trim($options['uid']);
        } else {
            throw new Registrar_Exception(
                'The ":domain_registrar" domain registrar is not fully configured. Please configure the :missing',
                [':domain_registrar' => 'Enom', ':missing' => 'Enom UID (reseller login id)'],
                3001
            );
        }

        if (isset($options['api_token']) && is_string($options['api_token']) && strlen(trim($options['api_token'])) > 0) {
            $this->config['api_token'] = trim($options['api_token']);
        }

        if (isset($options['pw']) && is_string($options['pw']) && strlen(trim($options['pw'])) > 0) {
            $this->config['pw'] = trim($options['pw']);
        }

        if ($this->_apiPassword() === '') {
            throw new Registrar_Exception(
                'The ":domain_registrar" domain registrar is not fully configured. Please configure the :missing',
                [':domain_registrar' => 'Enom', ':missing' => 'Enom API token'],
                3001
            );
        }

        if (isset($options['end_user_ip']) && is_string($options['end_user_ip'])) {
            $this->config['end_user_ip'] = trim($options['end_user_ip']);
        }

        if (isset($options['premium_contact_url']) && is_string($options['premium_contact_url'])) {
            $url = trim($options['premium_contact_url']);
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if (filter_var($url, FILTER_VALIDATE_URL) !== false && in_array($scheme, ['http', 'https'], true)) {
                $this->config['premium_contact_url'] = $url;
            }
        }
    }

    public function setHttpClient(\Symfony\Contracts\HttpClient\HttpClientInterface $client): void
    {
        $this->httpClientOverride = $client;
    }

    public function getHttpClient(): \Symfony\Contracts\HttpClient\HttpClientInterface
    {
        if ($this->httpClientOverride !== null) {
            return $this->httpClientOverride;
        }

        return parent::getHttpClient();
    }

    /**
     * FOSSBilling registrar “Enable Test Mode” must hit resellertest.enom.com.
     */
    public function enableTestMode()
    {
        $this->config['sandbox'] = true;

        return parent::enableTestMode();
    }

    /**
     * Registrar configuration for the FOSSBilling admin UI.
     *
     * @return array<string, mixed>
     */
    public static function getConfig(): array
    {
        return [
            'label' => 'Manages domains via the Enom reseller API. Enable FOSSBilling registrar test mode to use resellertest.enom.com (sandbox).',
            'form' => [
                'uid' => [
                    'text',
                    [
                        'label' => 'Enom UID',
                        'description' => 'Enom reseller account ID (login username)',
                        'required' => true,
                    ],
                ],
                'api_token' => [
                    'password',
                    [
                        'label' => 'Enom API token',
                        'description' => 'Preferred credential (ApiToken_*). Sent as the pw parameter. Never logged or returned in errors.',
                        'required' => false,
                        'secret' => true,
                    ],
                ],
                'pw' => [
                    'password',
                    [
                        'label' => 'Enom account password (legacy)',
                        'description' => 'Fallback when no API token is set. Never logged or returned in errors.',
                        'required' => false,
                        'secret' => true,
                    ],
                ],
                'end_user_ip' => [
                    'text',
                    [
                        'label' => 'EndUserIP for cron',
                        'description' => 'Public IP sent as EndUserIP when a purchase or renewal runs from cron or the command line. A browser request uses the visitor IP instead.',
                        'required' => false,
                    ],
                ],
                'premium_contact_url' => [
                    'text',
                    [
                        'label' => 'Premium contact URL',
                        'description' => 'Shown to the client when a name is premium. Premium names are never sold automatically. Use an http or https address.',
                        'required' => false,
                    ],
                ],
            ],
        ];
    }

    /**
     * Whether the SLD is available for new registration on this TLD.
     *
     * A premium or EAP name is never reported as available. FOSSBilling 0.8.9 reads only a
     * bool here, so the client message travels in a Registrar_Exception.
     */
    public function isDomainAvailable(Registrar_Domain $domain): bool
    {
        $data = $this->_check($domain);

        // Enom suffixes the keys (RRPCode1, Available1) only when several domains are
        // checked in one call, but some accounts index even a single-domain reply.
        // Read both shapes so availability never silently reports "not available".
        $available = false;
        $code = $this->_firstKey($data, ['RRPCode', 'RRPCode1']);
        if ($code !== null) {
            $available = trim($code) === '210';
        } else {
            $flag = $this->_firstKey($data, ['Available', 'Available1']);
            $available = $flag !== null && filter_var($flag, FILTER_VALIDATE_BOOLEAN);
        }

        if ($available && $this->_isPremium($data)) {
            $this->_logPremium($domain, $data, 'Check');

            throw $this->_premiumException();
        }

        return $available;
    }

    /**
     * Retail and cost of one year of every domain product, read with PE_GetRetailPricing.
     * Read-only. Values are returned as Enom sent them; the caller validates them.
     *
     * @see https://api.enom.com/docs/pe_getretailpricing
     *
     * @return list<array<string, string>>
     */
    public function getRetailPricing(): array
    {
        $data = $this->_makeRequest('PE_GetRetailPricing', [
            'TLDOnly' => '1',
            'Years' => '1',
        ]);
        if (!$this->_isTrue($data['Done'] ?? null)) {
            throw new Registrar_Exception('PE_GetRetailPricing was not completed');
        }

        $lower = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && (is_string($value) || is_numeric($value))) {
                $lower[strtolower($key)] = trim((string) $value);
            }
        }

        $fields = [
            'tld' => 'tld',
            'register' => 'registerprice',
            'register_enabled' => 'registerenabled',
            'renew' => 'renewprice',
            'renew_enabled' => 'renewenabled',
            'transfer' => 'transferprice',
            'transfer_enabled' => 'transferenabled',
            'cost_register' => 'resellerpricereg',
            'cost_renew' => 'resellerpricerenew',
            'cost_transfer' => 'resellerpricetran',
            'min_years' => 'minimumregistration',
        ];
        $rows = [];
        for ($i = 1; isset($lower['tld' . $i]); ++$i) {
            $row = [];
            foreach ($fields as $name => $key) {
                if (isset($lower[$key . $i])) {
                    $row[$name] = $lower[$key . $i];
                }
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            throw new Registrar_Exception('PE_GetRetailPricing returned no TLD rows');
        }

        return $rows;
    }

    /**
     * Cost of one year of a domain product, read with PE_GetProductPrice. Read-only.
     *
     * @see https://api.enom.com/docs/pe_getproductprice
     */
    public function getProductCost(string $tld, int $productType): ?string
    {
        if (!in_array($productType, self::DOMAIN_PRODUCT_TYPES, true)) {
            throw new Registrar_Exception('PE_GetProductPrice only reads domain registration, renewal and transfer');
        }
        $data = $this->_makeRequest('PE_GetProductPrice', [
            'ProductType' => (string) $productType,
            'TLD' => ltrim(strtolower(trim($tld)), '.'),
            'Years' => '1',
        ]);
        $price = $this->_firstKey($data, ['price', 'Price']);
        if ($price === null) {
            $price = $this->_deepKey($data, ['price', 'Price']);
        }

        return $price === null || trim($price) === '' ? null : trim($price);
    }

    /**
     * Best-effort: if the name is not available for new registration, assume it may be eligible for transfer.
     */
    /**
     * FOSSBilling calls this from guest/servicedomain/can_be_transferred and again when a
     * transfer is ordered, so a premium name is refused here before the client can pay.
     */
    public function isDomaincanBeTransferred(Registrar_Domain $domain): bool
    {
        try {
            $data = $this->_check($domain);
        } catch (Registrar_Exception) {
            return false;
        }
        if ($this->_isPremium($data)) {
            $this->_logPremium($domain, $data, 'transfer check');

            throw $this->_premiumException();
        }
        $code = $this->_firstKey($data, ['RRPCode', 'RRPCode1']);
        if ($code !== null) {
            return trim($code) === '211';
        }

        return $this->_checkFlag($data) === false;
    }

    /**
     * Register the domain with Enom {@see https://www.enom.com/API/docs/Purchase.htm}.
     */
    public function registerDomain(Registrar_Domain $domain): bool
    {
        $c = $domain->getContactRegistrar();
        if (!$c) {
            throw new Registrar_Exception('Registrant contact is required for Enom domain registration');
        }

        $params = array_merge(
            [
                'SLD' => $domain->getSld(),
                'TLD' => ltrim((string) $domain->getTld(false), '.'),
                'NumYears' => $domain->getRegistrationPeriod() ?: 1,
                'EndUserIP' => $this->_endUserIp(),
            ],
            $this->_registrantParams($c)
        );

        if (method_exists($c, 'getAddress2') && $c->getAddress2()) {
            $params['RegistrantAddress2'] = $c->getAddress2();
        }
        if (method_exists($c, 'getCompany') && $c->getCompany()) {
            $params['RegistrantOrganizationName'] = $c->getCompany();
        }

        $ns = $this->_nameserverParams($domain);
        if (count($ns) < 2) {
            $params['UseDNS'] = 'default';
            $this->_log(
                'warning',
                'Enom Purchase nameserver count for ' . $domain->getName() . ': ' . count($ns)
            );
        } else {
            $params = array_merge($params, $ns);
        }

        $this->_sendPaid('Purchase', $params, $domain, (int) $params['NumYears'], function () use ($domain): array {
            $this->_refusePremium($domain, 'Purchase');

            return [];
        });

        return true;
    }

    /**
     * Start / submit a transfer order using the auth (EPP) code.
     */
    public function transferDomain(Registrar_Domain $domain): bool
    {
        $auth = $domain->getEpp();
        if ($auth === null || trim((string) $auth) === '') {
            throw new Registrar_Exception('Auth / EPP code is required for Enom domain transfer');
        }

        $params = [
            'OrderType' => 'Autoverification',
            'DomainCount' => '1',
            'SLD1' => $domain->getSld(),
            'TLD1' => ltrim((string) $domain->getTld(false), '.'),
            'AuthInfo1' => (string) $auth,
            'EndUserIP' => $this->_endUserIp(),
        ];
        $contact = $domain->getContactRegistrar();
        if ($contact) {
            $params = array_merge($params, $this->_transferRegistrantParams($contact));
        }
        $data = $this->_sendPaid('TP_CreateOrder', $params, $domain, 0, function () use ($domain): array {
            $this->_refusePremium($domain, 'TP_CreateOrder');

            return [];
        });
        if ($data === []) {
            return true;
        }
        $orderId = $this->_transferOrderId($data);
        if ($this->_transferAwaitingConsent($data)) {
            $this->_log('info', 'Enom TP_CreateOrder pending consent id=' . $orderId);

            return true;
        }
        $this->_log('info', 'Enom TP_CreateOrder id=' . $orderId);

        return true;
    }

    /**
     * Renew the domain for {@see Registrar_Domain::getRegistrationPeriod()} years.
     */
    public function renewDomain(Registrar_Domain $domain): bool
    {
        $extend = [
            'SLD' => $domain->getSld(),
            'TLD' => ltrim((string) $domain->getTld(false), '.'),
            'NumYears' => $domain->getRegistrationPeriod() ?: 1,
            'EndUserIP' => $this->_endUserIp(),
        ];
        $years = (int) $extend['NumYears'];
        $this->_sendPaid('Extend', $extend, $domain, $years, function () use ($domain, $years): array {
            $before = $this->_expiryBeforeRenewal($domain);

            return [
                'expiry_before' => $before,
                'target' => $this->_renewalTarget($before, $years),
                'renewal_of' => $this->_renewalOf($domain, $years),
            ];
        });

        return true;
    }

    /**
     * Host contract: call after FOSSBilling has stored the renewed expiry and marked the
     * renewal invoice item executed. It removes the record of the renewal Enom confirmed, so
     * the next paid renewal of the domain can be sent. Until then, or until 30 days have
     * passed, another renewal of the domain stops for manual reconciliation.
     *
     * @return bool true when a confirmed renewal was recorded and its record removed
     */
    public function confirmRenewalRecorded(Registrar_Domain $domain): bool
    {
        $name = $this->_paidDomain($domain);
        $local = $this->_hostExpiry($domain);
        $removed = $this->_updateRecords('Extend', function (array $records) use ($name, $local): array {
            $found = $this->_findRecord($records, 'Extend', $name);
            if ($found === null || ($found[1]['state'] ?? '') !== 'remote_confirmed') {
                return [$records, null];
            }
            $target = (string) ($found[1]['target'] ?? '');
            if ($local === null || $target === '' || $local < $target) {
                return [$records, false];
            }
            unset($records[$found[0]]);

            return [$records, (string) ($found[1]['order_id'] ?? '')];
        });
        if (is_string($removed)) {
            $this->_log('info', 'Enom Extend for ' . $name . ' recorded by FOSSBilling, record cleared: order=' . $removed);

            return true;
        }
        if ($removed === false) {
            $this->_log('err', 'Enom Extend for ' . $name . ' was not cleared: FOSSBilling does not show the renewed expiry yet');
        }

        return false;
    }

    /**
     * Populate expiry, nameservers, and basic status from Enom {@see https://www.enom.com/API/docs/GetDomainInfo.htm}.
     */
    public function getDomainDetails(Registrar_Domain $domain)
    {
        $data = $this->_makeRequest('GetDomainInfo', [
            'SLD' => $domain->getSld(),
            'TLD' => ltrim((string) $domain->getTld(false), '.'),
            'responsetype' => 'xml',
        ]);

        $exp = $this->_firstKey($data, ['ExpiryDate', 'expiration-date', 'ExpirationDate', 'expiredate']);
        if ($exp === null) {
            // Enom nests the date: GetDomainInfo > status > expiration (e.g. "10/17/2027 9:43:20 PM").
            $exp = $this->_deepKey($data, ['expiration', 'Expiration', 'ExpirationDate']);
        }
        if ($exp !== null && is_string($exp)) {
            $ts = $this->_enomCalendarTime($exp);
            if ($ts !== null) {
                $domain->setExpirationTime($ts);
            }
        }

        $created = $this->_firstKey($data, ['CreateDate', 'registration-date', 'RegistrationDate']);
        if (is_string($created) && trim($created) !== '') {
            $ts = $this->_enomCalendarTime($created);
            if ($ts !== null) {
                $domain->setRegistrationTime($ts);
            }
        }

        $this->_applyNameservers($domain, $data);

        $status = $this->_firstKey($data, ['registrationstatus', 'RegistrationStatus', 'ServiceStatus']);
        if ($status === null) {
            $status = $this->_deepKey($data, ['registrationstatus', 'RegistrationStatus']);
        }
        if ($status === null) {
            $status = $this->_firstKey($data, ['status', 'Status']);
        }
        if ($status !== null && is_string($status) && method_exists($domain, 'setStatus')) {
            $domain->setStatus($status);
        }

        $privacy = $this->readIdProtectEnabled($domain);
        if ($privacy !== null && method_exists($domain, 'setPrivacyEnabled')) {
            $domain->setPrivacyEnabled($privacy);
        }

        $this->_syncRegLockToDomain($domain);

        return $domain;
    }

    /**
     * Update delegation name servers at the registry via Enom.
     */
    public function modifyNs(Registrar_Domain $domain): bool
    {
        $ns = $this->_nameserverParams($domain);
        if (count($ns) < 2) {
            // Never send a one-host or empty delegation. Enom documents an empty NS1 as
            // "no name servers", which would take the domain out of the DNS.
            throw new Registrar_Exception('At least two nameservers are required to update the delegation');
        }

        $params = array_merge(
            [
                'SLD' => $domain->getSld(),
                'TLD' => ltrim((string) $domain->getTld(false), '.'),
                'EndUserIP' => $this->_endUserIp(),
            ],
            $ns
        );

        $this->_assertDone($this->_makeRequest('ModifyNS', $params), 'ModifyNS');

        return true;
    }

    /**
     * Retrieve the transfer (auth) code from Enom.
     *
     * Enom documents {@see https://api.enom.com/docs/synchauthinfo SynchAuthInfo} to sync the
     * auth info at the registry and email it to the registrant. The auth code is never returned
     * to FOSSBilling or written to logs.
     */
    public function getEpp(Registrar_Domain $domain): string
    {
        $locked = $this->_readRegLock($domain);
        if ($locked === true || ($locked === null && method_exists($domain, 'getLocked') && $domain->getLocked())) {
            throw new Registrar_Exception(self::MSG_EPP_UNLOCK_FIRST, null, self::EPP_LOCKED_CODE);
        }

        $clientMessage = 'The transfer (auth) code could not be retrieved automatically. Please contact support to receive it.';

        try {
            $data = $this->_makeRequest('SynchAuthInfo', [
                'SLD' => $domain->getSld(),
                'TLD' => ltrim((string) $domain->getTld(false), '.'),
                'EmailEPP' => 'True',
                'RunSynchAutoInfo' => 'True',
                'EndUserIP' => $this->_endUserIp(),
            ]);
            $this->_assertDone($data, 'SynchAuthInfo');
        } catch (Registrar_Exception $e) {
            $this->_log(
                'warning',
                'Enom SynchAuthInfo failed for ' . $domain->getName() . ': ' . $e->getMessage()
            );

            throw new Registrar_Exception($clientMessage, null, 3004);
        }

        $this->_log('info', 'Enom SynchAuthInfo emailed transfer code to registrant for ' . $domain->getName());

        throw new Registrar_Exception(self::MSG_EPP_EMAILED, null, self::EPP_EMAILED_CODE);
    }

    /**
     * Reseller accounts cannot delete domains via this API surface.
     */
    public function deleteDomain(Registrar_Domain $domain): bool
    {
        throw new Registrar_Exception('Domain deletion is not supported by the Enom reseller API adapter');
    }

    /**
     * @see https://api.enom.com/docs/contacts Contacts
     * @see https://api.enom.com/docs/getcontacts GetContacts
     */
    public function modifyContact(Registrar_Domain $domain): bool
    {
        $registrant = $domain->getContactRegistrar();
        if (!$registrant instanceof Registrar_Domain_Contact) {
            throw new Registrar_Exception('Registrant contact is required to update domain contacts');
        }

        $this->_assertValidContactPhone($registrant);

        $existing = $this->_fetchContactsFlat($domain);
        if (
            $this->_registrantIrtpIdentityChanged($existing, $registrant)
            && !$this->contactsIrtpOptOut
            && !$this->contactsIrtpAcknowledged
        ) {
            throw new Registrar_Exception(self::MSG_IRTP_ACK_REQUIRED, null, self::IRTP_WARNING_CODE);
        }

        $roles = [
            'REGISTRANT' => $domain->getContactRegistrar() ?? $registrant,
            'ADMIN' => $domain->getContactAdmin() ?? $registrant,
            'TECH' => $domain->getContactTech() ?? $registrant,
        ];
        foreach ($roles as $type => $contact) {
            if (!$contact instanceof Registrar_Domain_Contact) {
                continue;
            }
            $params = array_merge($this->_domainSldTldParams($domain), $this->_contactsCommandParams($type, $contact));
            if ($type === 'REGISTRANT' && $this->contactsIrtpOptOut) {
                $params['IRTPOptOut'] = 'True';
            }
            $this->_assertDone($this->_makeRequest('Contacts', $params), 'Contacts');
        }

        $this->_applyContactsFromEnom($domain, $this->_fetchContactsFlat($domain));

        $this->_log('info', 'Enom contacts updated for ' . $domain->getName());

        return true;
    }

    /**
     * First-time activation only (after customer paid). Never sets Enom auto-renew.
     *
     * @see https://api.enom.com/docs/purchaseservices PurchaseServices (Service=WPPS, RenewName default 0)
     * @see https://api.enom.com/docs/enable-services EnableServices
     * @see https://api.enom.com/docs/get-wpps-info GetWPPSInfo
     */
    public function enablePrivacyProtection(Registrar_Domain $domain): bool
    {
        $base = $this->_wppsDomainParams($domain);
        $info = $this->_fetchWppsInfo($domain);
        $needsPurchase = !$this->_wppsSubscriptionActive($info);
        if ($needsPurchase) {
            $this->_makeRequest('PurchaseServices', array_merge($base, [
                'Service' => 'WPPS',
                'NumYears' => 1,
                'RenewName' => 0,
            ]));
            $info = $this->_fetchWppsInfo($domain);
        }
        if (!$this->_wppsEnabledFlag($info)) {
            $this->_makeRequest('EnableServices', array_merge($base, ['Service' => 'WPPS']));
        }
        $this->_ensureWppsAutoRenewOff($domain);
        if (method_exists($domain, 'setPrivacyEnabled')) {
            $domain->setPrivacyEnabled(true);
        }
        $this->_log('info', 'Enom ID Protect enabled for ' . $domain->getName());

        return true;
    }

    /**
     * Paid renewal at Enom (after FOSSBilling renewal invoice is paid).
     *
     * @see https://api.enom.com/docs/renew-services RenewServices (Service=WPPS)
     */
    public function renewIdProtect(Registrar_Domain $domain): bool
    {
        $base = $this->_wppsDomainParams($domain);
        $this->_makeRequest('RenewServices', array_merge($base, [
            'Service' => 'WPPS',
            'NumYears' => 1,
        ]));
        if (!$this->_wppsEnabledFlag($this->_fetchWppsInfo($domain))) {
            $this->_makeRequest('EnableServices', array_merge($base, ['Service' => 'WPPS']));
        }
        $this->_ensureWppsAutoRenewOff($domain);
        if (method_exists($domain, 'setPrivacyEnabled')) {
            $domain->setPrivacyEnabled(true);
        }
        $this->_log('info', 'Enom ID Protect renewed for ' . $domain->getName());

        return true;
    }

    /**
     * @see https://api.enom.com/docs/disable-services DisableServices
     * @see https://api.enom.com/docs/SetRenew SetRenew (WPPSRenew=0)
     */
    public function disablePrivacyProtection(Registrar_Domain $domain): bool
    {
        $base = $this->_wppsDomainParams($domain);
        $this->_makeRequest('DisableServices', array_merge($base, ['Service' => 'WPPS']));
        $this->_ensureWppsAutoRenewOff($domain);
        if (method_exists($domain, 'setPrivacyEnabled')) {
            $domain->setPrivacyEnabled(false);
        }
        $this->_log('info', 'Enom ID Protect disabled for ' . $domain->getName());

        return true;
    }

    /**
     * Whether Enom documents ID Protect for this TLD (GetTLDDetails WPPSAvailable).
     */
    public function idProtectSupportedForDomain(Registrar_Domain $domain): bool
    {
        $tld = ltrim((string) $domain->getTld(false), '.');
        if ($tld === '') {
            return false;
        }
        try {
            $data = $this->_makeRequest('GetTLDDetails', [
                'TLD' => $tld,
                'responsetype' => 'text',
            ]);
        } catch (Registrar_Exception $e) {
            $this->_log('warning', 'Enom GetTLDDetails for ID Protect on .' . $tld . ': ' . $e->getMessage());

            return false;
        }
        foreach (['WPPSAvailable', 'IDProtectAvailable', 'IDProtect'] as $key) {
            $v = $this->_firstKey($data, [$key]);
            if ($v !== null && $this->_isTrue($v)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enom PurchaseServices `Service` values for Sectigo (Comodo) SSL sold in Tajhost catalog.
     *
     * @see https://api.enom.com/docs/purchaseservices
     * @see https://api.enom.com/docs/pe_getproductprice SSL ProductType column
     *
     * @var array<string, int>
     */
    public const SSL_SERVICE_TO_PRODUCT_TYPE = [
        'Certificate-Comodo-Essential' => 211,
        'Certificate-Comodo-Instant' => 212,
        'Certificate-Comodo-Essential-Wildcard' => 214,
        'Certificate-Comodo-EV' => 221,
    ];

    /**
     * Wholesale cost for one year of an SSL SKU (PE_GetProductPrice).
     *
     * @see https://api.enom.com/docs/pe_getproductprice
     */
    public function getSslProductCost(string $serviceSku): ?string
    {
        $productType = self::SSL_SERVICE_TO_PRODUCT_TYPE[$serviceSku] ?? null;
        if ($productType === null) {
            throw new Registrar_Exception('Unknown Enom SSL product');
        }
        $data = $this->_makeRequest('PE_GetProductPrice', [
            'ProductType' => (string) $productType,
            'Years' => '1',
        ]);
        $price = $this->_firstKey($data, ['price', 'Price']);
        if ($price === null) {
            $price = $this->_deepKey($data, ['price', 'Price']);
        }

        return $price === null || trim((string) $price) === '' ? null : trim((string) $price);
    }

    /**
     * @see https://api.enom.com/docs/purchaseservices
     *
     * @return array{cert_id: int, order_id: int}
     */
    public function purchaseSslCertificate(string $serviceSku, int $numYears = 1): array
    {
        if (!isset(self::SSL_SERVICE_TO_PRODUCT_TYPE[$serviceSku])) {
            throw new Registrar_Exception('Unknown Enom SSL product');
        }
        $years = max(1, min(2, $numYears));
        $data = $this->_makeRequest('PurchaseServices', [
            'Service' => $serviceSku,
            'NumYears' => $years,
        ]);
        $this->_assertDone($data, 'PurchaseServices');

        return $this->resolveSslPurchaseIds($serviceSku, $data);
    }

    /**
     * Extract cert/order ids from a PurchaseServices reply, with CertGetCerts fallback.
     *
     * @param array<string, mixed> $purchaseResponse
     *
     * @return array{cert_id: int, order_id: int}
     */
    public function resolveSslPurchaseIds(string $serviceSku, array $purchaseResponse): array
    {
        $orderId = (int) trim((string) ($this->_scalarEnomKey($purchaseResponse, ['OrderID', 'orderid']) ?? '0'));
        $certId = (int) trim((string) ($this->_scalarEnomKey($purchaseResponse, ['CertID', 'CertificateID', 'certid']) ?? '0'));
        if ($certId <= 0) {
            $slot = $this->findSslCertificateSlot(
                $serviceSku,
                $orderId > 0 ? $orderId : null,
                null,
            );
            if ($slot !== null) {
                $certId = $slot['cert_id'];
                if ($orderId <= 0) {
                    $orderId = $slot['order_id'];
                }
            }
        }
        if ($certId <= 0) {
            $this->_logSslResponseFailure('PurchaseServices', $purchaseResponse);

            throw new Registrar_Exception('Enom did not return a certificate ID for this SSL purchase');
        }

        return ['cert_id' => $certId, 'order_id' => $orderId];
    }

    /**
     * Certificates awaiting configuration for one SSL SKU (no domain filter — unconfigured slots have no domain).
     *
     * @return list<array{cert_id: int, order_id: int, domain_name: string, cert_status_id: int, order_date: string, expiration_date: string, prod_type: int, prod_desc: string}>
     */
    public function listAwaitingConfigurationSslCertificates(string $serviceSku): array
    {
        if (!isset(self::SSL_SERVICE_TO_PRODUCT_TYPE[$serviceSku])) {
            return [];
        }
        $productType = (string) self::SSL_SERVICE_TO_PRODUCT_TYPE[$serviceSku];
        $filters = [
            'ProdType' => $productType,
            'CertStatusID' => 1,
            'PagingPageSize' => 50,
            'SortBy' => 'CertID',
            'SortByDirection' => 'Desc',
        ];
        try {
            $data = $this->certGetCerts($filters);
        } catch (Registrar_Exception $e) {
            $this->_log('warning', 'Enom CertGetCerts list awaiting failed: ' . $e->getMessage());

            return [];
        }
        $rows = $this->summarizeSslCertificates($data);
        $this->_logSslCertLookup('listAwaitingConfiguration', $filters, $rows);

        return $rows;
    }

    /**
     * Find an unconfigured certificate slot at Enom (idempotent retry / recovery).
     *
     * @return array{cert_id: int, order_id: int, domain_name: string, cert_status_id: int, order_date: string, expiration_date: string, prod_type: int, prod_desc: string}|null
     */
    public function findSslCertificateSlot(string $serviceSku, ?int $enomOrderId = null, ?string $domainName = null): ?array
    {
        $rows = $this->listAwaitingConfigurationSslCertificates($serviceSku);
        if ($rows === []) {
            $this->_logSslCertLookup('findSslCertificateSlot-empty', ['serviceSku' => $serviceSku], []);

            return null;
        }
        $domainNeedle = $domainName !== null ? strtolower(trim($domainName)) : '';

        if ($enomOrderId !== null && $enomOrderId > 0) {
            foreach ($rows as $row) {
                if ($row['order_id'] === $enomOrderId) {
                    return $row;
                }
            }
        }
        foreach ($rows as $row) {
            if ($domainNeedle !== '' && $this->sslDomainIsConfigured($row['domain_name'])
                && strtolower($row['domain_name']) !== $domainNeedle) {
                continue;
            }

            return $row;
        }
        $this->_logSslCertLookup(
            'findSslCertificateSlot-miss',
            ['serviceSku' => $serviceSku, 'enomOrderId' => $enomOrderId, 'domain' => $domainName],
            $rows
        );

        return null;
    }

    /**
     * Validate a cert id for manual admin link (read-only CertGetCertDetail).
     *
     * @return array{cert_id: int, order_id: int, domain_name: string, cert_status_id: int, order_date: string, expiration_date: string, prod_type: int, prod_desc: string}
     */
    public function validateSslCertificateForLink(string $serviceSku, int $certId): array
    {
        if ($certId <= 0) {
            throw new Registrar_Exception('Certificate ID is required');
        }
        $detail = $this->certGetCertDetail($certId);
        $row = $this->_sslRowFromEnomPayload($detail);
        $row['cert_id'] = $certId;
        $expectedType = self::SSL_SERVICE_TO_PRODUCT_TYPE[$serviceSku] ?? null;
        if ($expectedType !== null && $row['prod_type'] > 0 && $row['prod_type'] !== $expectedType) {
            throw new Registrar_Exception('Certificate product type does not match this SSL product');
        }
        if ($row['cert_status_id'] > 0 && $row['cert_status_id'] !== 1) {
            throw new Registrar_Exception('Certificate is not awaiting configuration at Enom');
        }

        return $row;
    }

    public function sslDomainIsConfigured(string $domainName): bool
    {
        $d = strtolower(trim($domainName));

        return $d !== '' && $d !== 'not configured' && $d !== 'n/a' && $d !== 'none';
    }

    public function parseEnomUsDate(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $ts = strtotime($value);
        if ($ts !== false) {
            return $ts;
        }
        $dt = \DateTime::createFromFormat('m/d/Y', $value);
        if ($dt instanceof \DateTimeInterface) {
            return $dt->getTimestamp();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array{cert_id: int, order_id: int, domain_name: string, cert_status_id: int, order_date: string, expiration_date: string, prod_type: int, prod_desc: string}>
     */
    public function summarizeSslCertificates(array $data): array
    {
        $rows = [];
        $this->_collectSslCertificateRows($data, $rows);
        $indexed = $this->_indexedSslCertificateRows($data);
        foreach ($indexed as $row) {
            if ($row['cert_id'] > 0) {
                $rows[] = $this->_normalizeSslCertRow($row);
            }
        }
        if ($rows === []) {
            return [];
        }
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $row = $this->_normalizeSslCertRow($row);
            $id = $row['cert_id'];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = $row;
        }
        usort($out, static fn (array $a, array $b): int => $b['cert_id'] <=> $a['cert_id']);

        return $out;
    }

    /**
     * @see https://api.enom.com/docs/cert-get-certs
     *
     * @param array<string, scalar|null> $filters
     *
     * @return array<string, mixed>
     */
    public function certGetCerts(array $filters = []): array
    {
        $params = ['PagingPageSize' => 25, 'StartPosition' => 1];
        foreach ($filters as $key => $value) {
            if ($value !== null && $value !== '') {
                $params[$key] = $value;
            }
        }

        return $this->_makeRequest('CertGetCerts', $params);
    }

    /**
     * @see https://api.enom.com/docs/cert-get-cert-detail
     *
     * @return array<string, mixed>
     */
    public function certGetCertDetail(int $certId): array
    {
        if ($certId <= 0) {
            throw new Registrar_Exception('Certificate ID is required');
        }
        $data = $this->_makeRequest('CertGetCertDetail', ['CertID' => (string) $certId]);
        $this->_assertDone($data, 'CertGetCertDetail');

        return $data;
    }

    /**
     * @see https://api.enom.com/docs/cert-parse-csr
     *
     * @return array<string, mixed>
     */
    public function certParseCsr(string $csr, int $certId = 0): array
    {
        if ($certId <= 0) {
            throw new Registrar_Exception('CertID is required');
        }
        $csr = $this->_normalizeSslCsr($csr);
        if ($csr === '') {
            throw new Registrar_Exception('CSR is required');
        }
        $data = $this->_makeRequest('CertParseCSR', [
            'CertID' => (string) $certId,
            'CSR' => $csr,
        ]);
        $this->_assertDone($data, 'CertParseCSR');

        return $this->_summarizeCertParseCsr($data);
    }

    /**
     * @see https://api.enom.com/docs/cert-get-approver-email
     *
     * @return list<string>
     */
    public function certGetApproverEmails(int $certId, string $domainName): array
    {
        if ($certId <= 0) {
            throw new Registrar_Exception('CertID is required');
        }
        $domainName = strtolower(trim($domainName));
        if ($domainName === '') {
            throw new Registrar_Exception('Domain name is required');
        }
        $data = $this->_makeRequest('CertGetApproverEmail', [
            'CertID' => (string) $certId,
            'Domain' => $domainName,
        ]);
        $this->_assertDone($data, 'CertGetApproverEmail');

        return $this->_collectApproverEmails($data);
    }

    /**
     * Admin/Tech/Billing contacts for CertConfigureCert (Comodo / Sectigo DV).
     *
     * @return array<string, string>
     */
    public function sslContactParamsForConfigure(object $client): array
    {
        $profile = [
            'first_name' => $this->_clientField($client, ['firstname', 'first_name']),
            'last_name' => $this->_clientField($client, ['lastname', 'last_name']),
            'email' => $this->_clientField($client, ['email']),
            'company' => $this->_clientField($client, ['company']),
            'address1' => $this->_clientField($client, ['address_1', 'address1']),
            'address2' => $this->_clientField($client, ['address_2', 'address2']),
            'city' => $this->_clientField($client, ['city']),
            'state' => $this->_clientField($client, ['state']),
            'country' => strtoupper($this->_clientField($client, ['country'])),
            'postcode' => $this->_clientField($client, ['postcode', 'zip']),
            'phone' => $this->_clientField($client, ['phone']),
        ];
        foreach (['first_name', 'last_name', 'email', 'address1', 'city', 'country'] as $required) {
            if ($profile[$required] === '') {
                throw new Registrar_Exception('Client profile is incomplete for SSL configuration (' . $required . ')');
            }
        }
        if ($profile['company'] === '') {
            $profile['company'] = trim($profile['first_name'] . ' ' . $profile['last_name']);
        }
        if ($profile['state'] === '') {
            $profile['state'] = $profile['city'];
        }
        if ($profile['postcode'] === '') {
            $profile['postcode'] = '00000';
        }
        if ($profile['address2'] === '') {
            $profile['address2'] = $profile['address1'];
        }
        $phone = $this->_formatSslPhone($profile['phone'], $profile['country']);
        $provinceChoice = in_array($profile['country'], ['CA'], true) ? 'P' : 'S';
        $out = [];
        foreach (['Admin', 'Tech', 'Billing'] as $role) {
            $out[$role . 'FName'] = $profile['first_name'];
            $out[$role . 'LName'] = $profile['last_name'];
            $out[$role . 'OrgName'] = $profile['company'];
            $out[$role . 'JobTitle'] = 'Administrator';
            $out[$role . 'Address1'] = $profile['address1'];
            $out[$role . 'Address2'] = $profile['address2'];
            $out[$role . 'City'] = $profile['city'];
            $out[$role . 'State'] = $profile['state'];
            $out[$role . 'Province'] = $profile['state'];
            $out[$role . 'StateProvinceChoice'] = $provinceChoice;
            $out[$role . 'PostalCode'] = $profile['postcode'];
            $out[$role . 'Country'] = $profile['country'];
            $out[$role . 'Phone'] = $phone;
            $out[$role . 'PhoneExt'] = '';
            $out[$role . 'Fax'] = $phone;
            $out[$role . 'EmailAddress'] = $profile['email'];
        }

        return $out;
    }

    /**
     * @see https://api.enom.com/docs/cert-configure-cert
     *
     * @param array<string, scalar|null> $params CertID, CSR, WebServerType, contact fields per Enom
     */
    public function certConfigureCert(array $params): bool
    {
        if (empty($params['CertID']) || empty($params['CSR'])) {
            throw new Registrar_Exception('CertID and CSR are required');
        }
        $params['CSR'] = $this->_normalizeSslCsr((string) $params['CSR']);
        $data = $this->_makeRequest('CertConfigureCert', $params);
        $this->_assertDone($data, 'CertConfigureCert');

        return true;
    }

    /**
     * @see https://api.enom.com/docs/cert-purchase-cert
     */
    public function certPurchaseCert(int $certId, string $approverEmail): bool
    {
        if ($certId <= 0 || trim($approverEmail) === '') {
            throw new Registrar_Exception('CertID and approver email are required');
        }
        $data = $this->_makeRequest('CertPurchaseCert', [
            'CertID' => (string) $certId,
            'ApproverEmail' => trim($approverEmail),
        ]);
        $this->_assertDone($data, 'CertPurchaseCert');

        return true;
    }

    /**
     * @see https://api.enom.com/docs/cert-resend-approver-email
     */
    public function certResendApproverEmail(int $certId): bool
    {
        if ($certId <= 0) {
            throw new Registrar_Exception('Certificate ID is required');
        }
        $data = $this->_makeRequest('CertResendApproverEmail', ['CertID' => (string) $certId]);
        $this->_assertDone($data, 'CertResendApproverEmail');

        return true;
    }

    /**
     * @see https://api.enom.com/docs/cert-reissue-cert
     */
    public function certReissueCert(int $certId, string $csr): bool
    {
        if ($certId <= 0 || trim($csr) === '') {
            throw new Registrar_Exception('CertID and CSR are required');
        }
        $data = $this->_makeRequest('CertReissueCert', [
            'CertID' => (string) $certId,
            'CSR' => $this->_normalizeSslCsr($csr),
        ]);
        $this->_assertDone($data, 'CertReissueCert');

        return true;
    }

    /**
     * @see https://api.enom.com/docs/cert-modify-order
     */
    public function certModifyOrder(int $certId, array $params): bool
    {
        if ($certId <= 0) {
            throw new Registrar_Exception('Certificate ID is required');
        }
        $params['CertID'] = (string) $certId;
        $data = $this->_makeRequest('CertModifyOrder', $params);
        $this->_assertDone($data, 'CertModifyOrder');

        return true;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function _summarizeCertParseCsr(array $data): array
    {
        $domain = $this->_firstKey($data, ['DomainName', 'CommonName', 'domainname', 'commonname']);
        if ($domain !== null && $domain !== '') {
            $data['DomainName'] = $domain;
            $data['CommonName'] = $domain;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function _collectApproverEmails(array $data): array
    {
        $emails = [];
        foreach ($data as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }
            if (preg_match('/^ApproverEmail\d*$/i', $key) === 1 && filter_var((string) $value, FILTER_VALIDATE_EMAIL)) {
                $emails[] = (string) $value;
            }
        }
        if ($emails === [] && isset($data['ApproverEmail']) && filter_var((string) $data['ApproverEmail'], FILTER_VALIDATE_EMAIL)) {
            $emails[] = (string) $data['ApproverEmail'];
        }

        return array_values(array_unique($emails));
    }

    private function _normalizeSslCsr(string $csr): string
    {
        $csr = trim($csr);
        if ($csr === '') {
            return '';
        }
        if (str_contains($csr, '\\n') && !str_contains($csr, "\n")) {
            $csr = str_replace('\\n', "\n", $csr);
        }
        $csr = str_replace(["\r\n", "\r"], "\n", $csr);

        return trim($csr);
    }

    /**
     * @param list<string> $names
     */
    private function _clientField(object $client, array $names): string
    {
        foreach ($names as $name) {
            if (isset($client->$name) && is_scalar($client->$name)) {
                return trim((string) $client->$name);
            }
        }
        foreach ($names as $name) {
            $getter = 'get' . str_replace(' ', '', ucwords(str_replace('_', ' ', $name)));
            if (method_exists($client, $getter)) {
                $value = $client->$getter();
                if (is_scalar($value)) {
                    return trim((string) $value);
                }
            }
        }

        return '';
    }

    private function _formatSslPhone(string $phone, string $country): string
    {
        $phone = trim($phone);
        if (preg_match('/^\+\d+\.[0-9]+$/', $phone) === 1) {
            return $phone;
        }
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        $cc = match (strtoupper($country)) {
            'AE' => '971',
            'GB', 'UK' => '44',
            'US' => '1',
            default => '971',
        };
        if (str_starts_with($digits, $cc)) {
            $local = substr($digits, strlen($cc));
        } else {
            $local = ltrim($digits, '0');
        }

        return '+' . $cc . '.' . $local;
    }

    /**
     * Renew an SSL certificate at Enom (after FOSSBilling renewal invoice is paid).
     *
     * @see https://api.enom.com/docs/renew-services
     */
    public function renewSslCertificate(string $serviceSku, int $certId, int $numYears = 1): bool
    {
        if ($certId <= 0 || !isset(self::SSL_SERVICE_TO_PRODUCT_TYPE[$serviceSku])) {
            throw new Registrar_Exception('CertID and a known SSL product are required');
        }
        $data = $this->_makeRequest('RenewServices', [
            'Service' => $serviceSku,
            'CertID' => (string) $certId,
            'NumYears' => max(1, min(2, $numYears)),
        ]);
        $this->_assertDone($data, 'RenewServices');

        return true;
    }

    /**
     * Read-only SSL reachability check (lists certs, does not purchase).
     *
     * @see https://api.enom.com/docs/cert-get-certs
     *
     * @return array<string, mixed>
     */
    public function testSslApi(): array
    {
        $out = [
            'ok' => false,
            'command' => 'CertGetCerts',
        ];
        try {
            $data = $this->certGetCerts(['PagingPageSize' => 1, 'CertStatusID' => 0]);
            $out['ok'] = true;
            $out['total_records'] = $this->_firstKey($data, ['TotalRecords', 'totalrecords']);

            return $out;
        } catch (Registrar_Exception $e) {
            $out['error'] = $e->getMessage();

            return $out;
        }
    }

    /**
     * @return bool|null true = masked, false = public, null = unknown
     *
     * @see https://api.enom.com/docs/get-wpps-info GetWPPSInfo (WPPSEnabled)
     */
    public function readIdProtectEnabled(Registrar_Domain $domain): ?bool
    {
        try {
            $info = $this->_fetchWppsInfo($domain);
        } catch (Registrar_Exception $e) {
            $this->_log('warning', 'Enom GetWPPSInfo for ' . $domain->getName() . ': ' . $e->getMessage());

            return null;
        }
        if (!$this->_wppsSubscriptionActive($info)) {
            return false;
        }

        return $this->_wppsEnabledFlag($info);
    }

    /**
     * @return array<string, mixed>
     */
    private function _fetchWppsInfo(Registrar_Domain $domain): array
    {
        $base = $this->_wppsDomainParams($domain);

        return $this->_makeRequest('GetWPPSInfo', array_merge($base, ['responsetype' => 'text']));
    }

    /**
     * @param array<string, mixed> $info GetWPPSInfo response
     */
    private function _wppsSubscriptionActive(array $info): bool
    {
        $exists = $this->_firstKey($info, ['WPPSExists', 'WppsExists', 'wppsexists']);
        if ($exists === null || !$this->_isTrue($exists)) {
            return false;
        }
        $expRaw = $this->_firstKey($info, ['WPPSExpDate', 'WppsExpDate', 'wppsexpdate', 'WPPSExpdate']);
        if ($expRaw === null || trim((string) $expRaw) === '') {
            return true;
        }
        $ts = strtotime((string) $expRaw);
        if ($ts === false) {
            return true;
        }

        return $ts >= strtotime('today UTC');
    }

    /**
     * @param array<string, mixed> $info
     */
    private function _wppsEnabledFlag(array $info): bool
    {
        $enabled = $this->_firstKey($info, ['WPPSEnabled', 'WppsEnabled', 'wppenabled']);

        return $enabled !== null && $this->_isTrue($enabled);
    }

    /**
     * Turn off Enom-side WPPS auto-renew; Taj Host bills renewals.
     *
     * SetRenew lists RenewFlag as required and WPPSRenew as optional; read the domain flag via GetRenew
     * and pass it unchanged so only WPPS auto-renew changes.
     *
     * @see https://api.enom.com/docs/GetRenew GetRenew (RenewName)
     * @see https://api.enom.com/docs/SetRenew SetRenew (RenewFlag, WPPSRenew)
     */
    private function _ensureWppsAutoRenewOff(Registrar_Domain $domain): void
    {
        $base = $this->_wppsDomainParams($domain);
        try {
            $renewFlag = $this->_readDomainRenewFlag($domain);
            $this->_makeRequest('SetRenew', array_merge($base, [
                'RenewFlag' => $renewFlag,
                'WPPSRenew' => '0',
            ]));
        } catch (Registrar_Exception $e) {
            $this->_log('warning', 'Enom SetRenew WPPSRenew=0 for ' . $domain->getName() . ': ' . $e->getMessage());
        }
    }

    /**
     * @see https://api.enom.com/docs/GetRenew GetRenew
     */
    private function _readDomainRenewFlag(Registrar_Domain $domain): string
    {
        $base = $this->_wppsDomainParams($domain);
        $data = $this->_makeRequest('GetRenew', array_merge($base, ['responsetype' => 'text']));
        $flag = $this->_firstKey($data, ['RenewName', 'RenewFlag', 'renewname', 'renewflag']);
        if ($flag === null) {
            return '0';
        }

        return $this->_isTrue($flag) ? '1' : '0';
    }

    /**
     * @return array{SLD: string, TLD: string}
     */
    private function _wppsDomainParams(Registrar_Domain $domain): array
    {
        $sld = trim((string) $domain->getSld());
        $tld = ltrim((string) $domain->getTld(false), '.');
        if ($sld === '' || $tld === '') {
            throw new Registrar_Exception('Domain SLD and TLD are required for ID Protect');
        }

        return ['SLD' => $sld, 'TLD' => $tld];
    }

    /**
     * @see https://api.enom.com/docs/SetRegLock SetRegLock (UnlockRegistrar=0)
     */
    public function lock(Registrar_Domain $domain): bool
    {
        $this->_setRegLock($domain, false);
        if (method_exists($domain, 'setLocked')) {
            $domain->setLocked(true);
        }
        $this->_log('info', 'Enom registrar lock enabled for ' . $domain->getName());

        return true;
    }

    /**
     * @see https://api.enom.com/docs/SetRegLock SetRegLock (UnlockRegistrar=1)
     */
    public function unlock(Registrar_Domain $domain): bool
    {
        $this->_setRegLock($domain, true);
        if (method_exists($domain, 'setLocked')) {
            $domain->setLocked(false);
        }
        $this->_log('info', 'Enom registrar lock removed for ' . $domain->getName());

        return true;
    }

    /**
     * ICANN registrant verification summary from GetContacts, or null when unknown.
     *
     * @see https://api.enom.com/docs/getcontacts GetContacts (RAA_StatusDesc)
     */
    public function readRegistrantVerificationStatus(Registrar_Domain $domain): ?string
    {
        try {
            $flat = $this->_fetchContactsFlat($domain);
        } catch (Registrar_Exception $e) {
            $this->_log('warning', 'Enom GetContacts for RAA status on ' . $domain->getName() . ': ' . $e->getMessage());

            return null;
        }

        return $this->_mapRaaStatusFromGetContacts($flat);
    }

    /**
     * @param array<string, mixed> $flat GetContacts key=value reply
     */
    private function _mapRaaStatusFromGetContacts(array $flat): string
    {
        $desc = trim((string) ($this->_firstKey($flat, ['RAA_StatusDesc', 'raa_statusdesc']) ?? ''));
        $status = trim((string) ($this->_firstKey($flat, ['RAA_Status', 'raa_status']) ?? ''));
        $descLower = strtolower($desc);
        $statusLower = strtolower($status);

        if ($descLower !== '') {
            if (str_contains($descLower, 'suspend')) {
                return self::RAA_STATUS_SUSPENDED;
            }
            if (str_contains($descLower, 'pending') || str_contains($descLower, 'unverified')) {
                return self::RAA_STATUS_PENDING;
            }
            if (str_contains($descLower, 'verif')) {
                return self::RAA_STATUS_VERIFIED;
            }
        }

        if (in_array($statusLower, ['false', '0', 'no'], true)) {
            return self::RAA_STATUS_VERIFIED;
        }
        if (in_array($statusLower, ['true', '1', 'yes'], true)) {
            return self::RAA_STATUS_PENDING;
        }
        if ($statusLower !== '' && !in_array($statusLower, ['false', 'true'], true)) {
            if (str_contains($statusLower, 'suspend')) {
                return self::RAA_STATUS_SUSPENDED;
            }
            if (str_contains($statusLower, 'pending')) {
                return self::RAA_STATUS_PENDING;
            }
        }

        if ($desc === '' && $status === '') {
            return self::RAA_STATUS_UNKNOWN;
        }

        return self::RAA_STATUS_UNKNOWN;
    }

    /**
     * @see https://api.enom.com/docs/raa_resendnotification RAA_ResendNotification
     */
    public function resendRegistrantVerification(Registrar_Domain $domain): bool
    {
        $flat = $this->_fetchContactsFlat($domain);
        $code = $this->_firstKey($flat, ['VerificationCode', 'verificationcode', 'RegistrantVerificationCode']);
        if ($code === null || trim((string) $code) === '') {
            throw new Registrar_Exception('No pending registrant verification code was returned for this domain');
        }
        $registrant = $domain->getContactRegistrar();
        if (!$registrant instanceof Registrar_Domain_Contact) {
            throw new Registrar_Exception('Registrant contact is required to resend verification email');
        }
        [$first, $last] = $this->_splitName((string) $registrant->getName());
        $email = trim((string) $registrant->getEmail());
        if ($email === '') {
            throw new Registrar_Exception('Registrant email is required to resend verification email');
        }

        $this->_assertDone($this->_makeRequest('RAA_ResendNotification', [
            'DomainName' => $domain->getName(),
            'VerificationCode' => trim((string) $code),
            'FirstName' => $first !== '' ? $first : (string) $registrant->getFirstname(),
            'LastName' => $last !== '' ? $last : (string) $registrant->getLastname(),
            'EmailAddress' => $email,
        ]), 'RAA_ResendNotification');

        $this->_log('info', 'Enom RAA verification email resent for ' . $domain->getName());

        return true;
    }

    /**
     * Client-area copy for the IRTP warning (English). Theme should show the Arabic catalogue string too.
     */
    public static function clientIrtpWarningEn(): string
    {
        return self::MSG_IRTP_ACK_REQUIRED;
    }

    /**
     * Unlock helper note for the client area (English).
     */
    public static function clientUnlockTransferNoteEn(): string
    {
        return 'Unlock only when you are transferring this domain to another registrar.';
    }

    /**
     * FOSSBilling hosting-server convention: ping Enom with GetBalance (credentials + JSON/XML/text parse).
     * Does not register a domain.
     */
    public function testConnection(): bool
    {
        $result = $this->testApi();
        if (empty($result['ok'])) {
            throw new Registrar_Exception((string) ($result['error'] ?? 'Enom connection test failed'));
        }

        return true;
    }

    /**
     * Admin / diagnostic ping. Never logs UID/PW. Safe to call from FOSS admin API.
     *
     * @return array<string, mixed>
     */
    public function testApi(): array
    {
        $host = parse_url($this->_apiBaseUrl(), PHP_URL_HOST) ?: '';
        $out = [
            'ok' => false,
            'adapter_build' => self::ADAPTER_BUILD,
            'host' => is_string($host) ? $host : '',
            'sandbox' => $this->_isSandbox(),
            'command' => 'GetBalance',
        ];

        try {
            $data = $this->_makeRequest('GetBalance');
            $out['ok'] = true;
            $out['balance'] = $this->_firstKey($data, ['AvailableBalance', 'Balance']);
            $out['reseller'] = $this->_firstKey($data, ['Reseller']);
            $out['http_status'] = $this->lastHttpMeta['http_status'] ?? null;
            $out['content_type'] = $this->lastHttpMeta['content_type'] ?? null;
            $out['parsed_as'] = $this->lastHttpMeta['parsed_as'] ?? null;

            return $out;
        } catch (Registrar_Exception $e) {
            $out['error'] = $e->getMessage();
            $out['http_status'] = $this->lastHttpMeta['http_status'] ?? null;
            $out['content_type'] = $this->lastHttpMeta['content_type'] ?? null;
            $out['parsed_as'] = $this->lastHttpMeta['parsed_as'] ?? null;
            $out['body_snippet'] = $this->lastHttpMeta['body_snippet'] ?? null;

            return $out;
        }
    }

    /**
     * Execute a POST to Enom interface.asp. Credentials stay in the body.
     *
     * @param string $command Enom Command= value (e.g. Check, Purchase, GetBalance)
     * @param array<string, scalar|null> $params Additional query parameters (UID/PW/ResponseType added automatically)
     *
     * @return array<string, mixed> Parsed body (InterfaceResponse merged to top level where applicable)
     *
     * @throws Registrar_Exception
     */
    private function _makeRequest(string $command, array $params = []): array
    {
        $this->lastHttpMeta = [];
        $this->lastFailure = '';
        $base = $this->_apiBaseUrl();

        $query = array_merge(
            [
                'command' => $command,
                'uid' => $this->config['uid'],
                'pw' => $this->_apiPassword(),
                'responsetype' => 'text',
            ],
            $params
        );
        foreach ($query as $key => $value) {
            if (preg_match('/^(?:pw|authinfo\d*|authcode|eppcode)$/i', (string) $key) === 1 && is_string($value) && strlen(trim($value)) >= 4) {
                $this->sentSecrets[] = trim($value);
            }
        }
        $this->sentSecrets = array_values(array_unique($this->sentSecrets));

        $host = parse_url($base, PHP_URL_HOST);
        $this->_log('debug', 'Enom API [' . self::ADAPTER_BUILD . '] POST ' . $command . ' host=' . (is_string($host) ? $host : ''));

        $client = $this->getHttpClient()->withOptions(['timeout' => 90]);
        $body = '';

        try {
            $response = $client->request('POST', $base, ['body' => $query]);
            $body = $response->getContent(false);
            $this->lastHttpMeta['http_status'] = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $ct = $headers['content-type'][0] ?? $headers['Content-Type'][0] ?? '';
            $this->lastHttpMeta['content_type'] = is_string($ct) ? $ct : '';
        } catch (\Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface $e) {
            $this->lastFailure = 'transport';
            $this->_log('err', 'Enom HTTP error: ' . $e->getMessage());
            throw new Registrar_Exception('Enom HTTP request failed');
        } catch (\Throwable $e) {
            $this->lastFailure = 'transport';
            $this->_log('err', 'Enom transport error for ' . $command . ': ' . $e->getMessage());
            throw new Registrar_Exception('Enom request failed');
        }

        $status = (int) ($this->lastHttpMeta['http_status'] ?? 0);
        if ($status < 200 || $status >= 300) {
            $this->lastFailure = 'transport';
            $this->_log('err', 'Enom HTTP status ' . $status . ' for ' . $command);
            throw new Registrar_Exception('Enom HTTP request failed');
        }

        $this->lastFailure = 'reply';
        $flat = $this->_parseEnomBody($body, $command);
        $unexpected = function (string $why) use ($body, $command): Registrar_Exception {
            $this->_log('err', 'Enom unexpected response to ' . $command . ' (' . $why . '): ' . ($this->lastHttpMeta['body_snippet'] ?? $this->_diagnosticBody($body, $command)));

            return new Registrar_Exception('unexpected response: check credentials / IP allow-list / WAF');
        };

        $rawCount = $flat['ErrCount'] ?? null;
        if (!is_string($rawCount) || preg_match('/^\d{1,3}$/', trim($rawCount)) !== 1) {
            throw $unexpected('ErrCount is not a count');
        }
        $errCount = (int) trim($rawCount);
        $rrp = $this->_firstKey($flat, ['RRPCode']);

        if ($errCount > 0) {
            if ($rrp !== null && in_array(trim($rrp), self::WRITE_OK_CODES, true)) {
                throw $unexpected('an error with a success code');
            }
            $this->lastFailure = 'api';
            $msg = $this->_redactSecrets($this->_enomErrorMessage($flat));
            $this->_log('err', 'Enom API error: ' . $msg);
            throw new Registrar_Exception($msg);
        }

        if ($this->_enomErrorMessage($flat, '') !== '') {
            throw $unexpected('error text with ErrCount 0');
        }
        if (array_key_exists('Done', $flat) && !$this->_isTrue($flat['Done'])) {
            throw $unexpected('Done is not true');
        }

        $this->lastFailure = '';

        /** @var array<string, mixed> $flat */
        return $flat;
    }

    private function _isSandbox(): bool
    {
        return !empty($this->config['sandbox']);
    }

    private function _apiBaseUrl(): string
    {
        return $this->_isSandbox() ? self::URL_TEST : self::URL_PRODUCTION;
    }

    /**
     * Enom text replies start with `;URL Interface` comments, then key=value lines.
     * XML/HTML may follow the same preamble. JSON is rare.
     *
     * @return array<string, mixed>
     */
    private function _parseEnomBody(string $body, string $command = ''): array
    {
        $snippet = $this->_diagnosticBody($body, $command);
        $this->lastHttpMeta['body_snippet'] = $snippet;

        $normalized = $this->_normalizeEnomBody($body);

        if (is_array(json_decode($normalized, true))) {
            $this->lastHttpMeta['parsed_as'] = 'json';
            $this->_log('err', 'Enom JSON reply refused [' . self::ADAPTER_BUILD . '] snippet=' . $snippet);

            throw new Registrar_Exception('unexpected response: check credentials / IP allow-list / WAF');
        }

        $trim = ltrim($normalized);
        $looksXml = $trim !== '' && ($trim[0] === '<' || strncasecmp($trim, '<?xml', 5) === 0)
            && !preg_match('/<(?:html|body|strong)\b/i', substr($trim, 0, 240));
        if ($looksXml && function_exists('simplexml_load_string')) {
            $xml = @simplexml_load_string($normalized, 'SimpleXMLElement', LIBXML_NOCDATA);
            if ($xml instanceof \SimpleXMLElement) {
                $asJson = json_decode(json_encode($xml), true);
                if (is_array($asJson)) {
                    $this->lastHttpMeta['parsed_as'] = 'xml';

                    return $this->_flattenEnom($asJson);
                }
            }
        }

        $html = $this->_parseEnomHtml($normalized);
        if ($html !== null) {
            $this->lastHttpMeta['parsed_as'] = 'html';

            return $html;
        }

        $text = $this->_parseEnomText($normalized);
        if ($text !== null) {
            $this->lastHttpMeta['parsed_as'] = 'text';

            return $text;
        }

        $status = $this->lastHttpMeta['http_status'] ?? 0;
        $ctype = $this->lastHttpMeta['content_type'] ?? '';
        $this->_log(
            'err',
            'Enom unexpected response [' . self::ADAPTER_BUILD . '] HTTP ' . $status
            . ' content-type=' . $ctype . ' snippet=' . $snippet
        );

        throw new Registrar_Exception('unexpected response: check credentials / IP allow-list / WAF');
    }

    /**
     * Drop `;URL Interface` banner lines and treat HTML &lt;br&gt; as newlines.
     */
    private function _normalizeEnomBody(string $body): string
    {
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body) ?? $body;
        $body = str_ireplace(['<br />', '<br/>', '<br>'], "\n", $body);

        $lines = preg_split("/\r\n|\n|\r/", $body) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $trim = trim($line);
            if ($trim === '' && $kept === []) {
                continue;
            }
            if ($trim !== '' && ($trim[0] === ';' || strncmp($trim, '&#59;', 5) === 0)) {
                continue;
            }
            $kept[] = $line;
        }

        return trim(implode("\n", $kept));
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    private function _flattenEnom(array $decoded): array
    {
        $ir = $decoded['InterfaceResponse'] ?? $decoded['interface-response'] ?? $decoded['interface_response'] ?? null;
        if (is_array($ir)) {
            // One level only. Nested blocks such as GetDomainInfo/services stay arrays.
            return array_merge($decoded, $ir);
        }

        $errors = $decoded['errors'] ?? $decoded['Errors'] ?? null;
        if (is_array($errors) && !isset($decoded['Err1'])) {
            $i = 1;
            foreach ($errors as $err) {
                if (is_string($err) && $err !== '') {
                    $decoded['Err' . $i] = $err;
                    ++$i;
                } elseif (is_array($err) && isset($err[0]) && is_string($err[0])) {
                    $decoded['Err' . $i] = $err[0];
                    ++$i;
                }
            }
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function _parseEnomText(string $body): ?array
    {
        $lines = preg_split("/\r\n|\n|\r/", $body) ?: [];
        $out = [];
        $kv = 0;
        foreach ($lines as $line) {
            $line = trim(html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($line === '' || str_starts_with($line, ';')) {
                continue;
            }
            $line = preg_replace('/^<STRONG>\s*/i', '', $line) ?? $line;
            $line = preg_replace('/<\/STRONG>/i', '', $line) ?? $line;
            if (str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
            } elseif (preg_match('/^([A-Za-z][A-Za-z0-9_]*)\s*:\s*(.*)$/', $line, $m)) {
                $k = $m[1];
                $v = $m[2];
            } else {
                continue;
            }
            $k = trim($k);
            if ($k === '' || str_starts_with($k, ';')) {
                continue;
            }
            $out[$k] = trim($v);
            ++$kv;
        }
        if ($kv >= 1 && (isset($out['ErrCount']) || isset($out['Command']) || isset($out['Done']) || isset($out['Balance']) || isset($out['AvailableBalance']))) {
            return $out;
        }
        if ($kv >= 3) {
            return $out;
        }

        return null;
    }

    /**
     * Enom ResponseType=HTML: `<STRONG>Key: </STRONG>Value`.
     *
     * @return array<string, mixed>|null
     */
    private function _parseEnomHtml(string $body): ?array
    {
        if (!preg_match('/<STRONG>/i', $body) && !preg_match('/<HTML>/i', $body)) {
            return null;
        }
        $out = [];
        if (preg_match_all('/<STRONG>\s*([^<:]+):\s*<\/STRONG>\s*([^<]*)/i', $body, $m, PREG_SET_ORDER)) {
            foreach ($m as $row) {
                $k = trim($row[1]);
                if ($k === '') {
                    continue;
                }
                $out[$k] = trim(html_entity_decode($row[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        if ($out === []) {
            return null;
        }
        if (isset($out['ErrCount']) || isset($out['Command']) || isset($out['Done']) || count($out) >= 3) {
            return $out;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $flat
     */
    private function _enomErrorMessage(array $flat, string $default = 'Enom API reported an error'): string
    {
        $msg = '';
        $nested = $flat['errors'] ?? $flat['Errors'] ?? null;
        if (is_array($nested)) {
            foreach ($nested as $err) {
                if (is_string($err) && $err !== '') {
                    $msg .= ($msg !== '' ? '; ' : '') . $err;
                } elseif (is_array($err)) {
                    $first = reset($err);
                    if (is_string($first) && $first !== '') {
                        $msg .= ($msg !== '' ? '; ' : '') . $first;
                    }
                }
            }
        }
        for ($i = 1; $i <= 9; ++$i) {
            $ek = 'Err' . $i;
            if (!empty($flat[$ek]) && is_string($flat[$ek])) {
                $msg .= ($msg !== '' ? '; ' : '') . $flat[$ek];
            }
        }

        return $msg === '' ? $default : $msg;
    }

    private function _diagnosticBody(string $body, string $command): string
    {
        if (in_array($command, self::SNIPPET_COMMANDS, true)) {
            return $this->_bodySnippet($body);
        }
        $this->lastHttpMeta['body_bytes'] = strlen($body);

        return 'bytes=' . strlen($body) . ' (body not logged for ' . $command . ')';
    }

    private function _bodySnippet(string $body): string
    {
        $len = strlen($body);
        $this->lastHttpMeta['body_bytes'] = $len;
        $one = str_replace(["\r\n", "\r", "\n"], ' | ', $body);
        $one = $this->_redactSecrets($one);
        if (strlen($one) > 500) {
            $one = substr($one, 0, 500) . '…';
        }

        return 'bytes=' . $len . ' ' . $one;
    }

    /**
     * Masks the token and auth codes by name (pw, password, AuthCode, EPPCode, AuthInfoN) in
     * any case and position, then every value this session sent under those names.
     */
    private function _redactSecrets(string $s): string
    {
        // XML elements named like a secret, with or without a namespace prefix or CDATA.
        $s = preg_replace(
            '/<((?:[\w.-]+:)?(?:pw|password|auth_?code|epp_?code|auth_?info\d*))(\s[^>]*)?>.*?<\/\1\s*>/is',
            '<$1$2>***</$1>',
            $s
        ) ?? $s;
        $s = preg_replace(
            '/\b(pw|password|auth_?code|epp_?code|auth_?info\d*)("?\s*(?:=|:|%3D)\s*"?)[^&\s"\'<>|;,]+/i',
            '$1$2***',
            $s
        ) ?? $s;
        $secrets = $this->sentSecrets;
        if (is_string($this->config['pw']) && strlen($this->config['pw']) >= 4) {
            $secrets[] = $this->config['pw'];
        }
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($secrets as $secret) {
            $s = str_ireplace([$secret, rawurlencode($secret)], '***', $s);
        }

        return $s;
    }

    private function _log(string $level, string $message): void
    {
        $this->getLog()->{$level}($this->_redactSecrets($message));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _assertDone(array $data, string $action): void
    {
        $doneOk = false;
        if (array_key_exists('Done', $data)) {
            $done = $data['Done'];
            $doneOk = $done === true || $done === 1 || $done === '1' || (is_string($done) && strcasecmp($done, 'true') === 0);
            if (!$doneOk) {
                throw new Registrar_Exception($action . ' was not completed');
            }
        }
        $rrpOk = false;
        $code = $this->_firstKey($data, ['RRPCode']);
        if ($code !== null) {
            if (!in_array(trim($code), self::WRITE_OK_CODES, true)) {
                throw new Registrar_Exception($action . ' was refused');
            }
            $rrpOk = true;
            if (trim($code) === '1300') {
                $orderId = $this->_firstKey($data, ['OrderID', 'orderid']);
                $this->_log('info', 'Enom ' . $action . ' queued RRPCode=1300 order=' . (string) $orderId);
            }
        }
        if (in_array($action, self::WRITE_COMMANDS, true) && !$doneOk && !$rrpOk) {
            throw new Registrar_Exception($action . ' was not completed');
        }
    }

    /**
     * A paid command counts as done only with Done=true, no unknown RRPCode, and proof of
     * the order: RRPCode 200/1300 or a non-zero order id. TP_CreateOrder always needs the id.
     *
     * @param array<string, mixed> $data
     */
    private function _assertPaidDone(array $data, string $command): void
    {
        if (!$this->_isTrue($data['Done'] ?? null)) {
            throw new Registrar_Exception($command . ' was not completed');
        }
        $code = $this->_firstKey($data, ['RRPCode']);
        if ($code !== null && !in_array(trim($code), self::WRITE_OK_CODES, true)) {
            throw new Registrar_Exception($command . ' was refused');
        }
        $orderId = $command === 'TP_CreateOrder'
            ? $this->_transferOrderId($data)
            : (string) $this->_firstKey($data, ['OrderID', 'orderid']);
        $hasOrder = preg_match('/^0*[1-9]\d*$/', trim($orderId)) === 1;
        if ($command === 'TP_CreateOrder' ? !$hasOrder : ($code === null && !$hasOrder)) {
            throw new Registrar_Exception($command . ' was not completed');
        }
        if ($code !== null && trim($code) === '1300') {
            $this->_log('info', 'Enom ' . $command . ' queued RRPCode=1300 order=' . $orderId);
        }
    }

    /**
     * @see https://api.enom.com/docs/check
     *
     * @return array<string, mixed>
     */
    private function _check(Registrar_Domain $domain): array
    {
        return $this->_makeRequest('Check', [
            'SLD' => $domain->getSld(),
            'TLD' => ltrim((string) $domain->getTld(false), '.'),
        ]);
    }

    /**
     * Check version 1 returns IsPremiumName and IsEAP (indexed when several names are checked).
     * Version 2 nests IsPremium under Domains > Domain. An EAP name carries an extra fee, so it
     * is refused the same way.
     *
     * @param array<string, mixed> $data
     */
    private function _isPremium(array $data): bool
    {
        foreach (['IsPremiumName', 'IsPremiumName1', 'IsPremium', 'IsPremium1', 'IsEAP', 'IsEAP1'] as $key) {
            if ($this->_isTrue($this->_deepKey($data, [$key]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs just before a paid command. A premium name, or a Check reply without a result code,
     * stops the order before Purchase or TP_CreateOrder is sent.
     */
    private function _refusePremium(Registrar_Domain $domain, string $command): void
    {
        $data = $this->_check($domain);
        $code = $this->_firstKey($data, ['RRPCode', 'RRPCode1']);
        $available = $code !== null ? match (trim($code)) {
            '210' => true,
            '211' => false,
            default => null,
        } : $this->_checkFlag($data);
        if ($available === null) {
            $this->_log('err', 'Enom Check before ' . $command . ' for ' . $domain->getName() . ' had no known result code');

            throw new Registrar_Exception('The premium status of this domain could not be confirmed. Please contact support.');
        }
        if ($this->_isPremium($data)) {
            $this->_logPremium($domain, $data, $command);

            throw $this->_premiumException();
        }
        if ($available !== ($command === 'Purchase')) {
            $this->_log('warning', 'Enom Check before ' . $command . ' for ' . $domain->getName() . ' returned ' . ($code ?? 'Available'));

            throw new Registrar_Exception(self::MSG_NOT_AVAILABLE, [':domain' => $this->_paidDomain($domain)]);
        }
    }

    /**
     * The Check Available flag as a strict boolean, or null when missing or unreadable.
     *
     * @param array<string, mixed> $data
     */
    private function _checkFlag(array $data): ?bool
    {
        $flag = $this->_firstKey($data, ['Available', 'Available1']);

        return $flag === null ? null : filter_var(trim($flag), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _logPremium(Registrar_Domain $domain, array $data, string $command): void
    {
        $price = $this->_deepKey($data, ['PremiumPrice', 'ExpectedCustomerSuppliedPrice', 'Registration']);
        $this->_log(
            'warning',
            'Enom premium name refused before ' . $command . ': ' . $domain->getName()
            . ' price=' . ($price ?? 'unknown')
        );
    }

    private function _premiumException(): Registrar_Exception
    {
        $url = (string) $this->config['premium_contact_url'];
        if ($url === '') {
            return new Registrar_Exception('Premium domain — price on request. Please contact us.', null, self::PREMIUM_ERROR_CODE);
        }

        return new Registrar_Exception('Premium domain — price on request. Contact us: :url', [':url' => $url], self::PREMIUM_ERROR_CODE);
    }

    private function _isTrue(mixed $value): bool
    {
        if ($value === true || $value === 1) {
            return true;
        }

        return is_string($value) && filter_var(trim($value), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Reserve, send, and clear one paid command.
     *
     * The reservation is written under an exclusive lock, atomically, before the command is
     * sent. Any read, parse or write failure stops the command. A reply that does not prove
     * the order, and every transport error, keeps the record as "unknown". A record that is
     * not cleared is never sent again: the next attempt reconciles it from Enom instead.
     *
     * @param array<string, scalar|null> $params
     * @param \Closure(): array<string, string> $preflight Read-only checks run before the reservation
     *
     * @return array<string, mixed> The Enom reply, or [] when an earlier order was reconciled
     */
    private function _sendPaid(string $command, array $params, Registrar_Domain $domain, int $years, \Closure $preflight): array
    {
        $name = $this->_paidDomain($domain);
        $find = fn (array $records): ?array => $this->_findRecord($records, $command, $name);

        $found = $this->_updateRecords($command, static fn (array $records): array => [$records, $find($records)]);
        if ($found !== null && ($found[1]['state'] ?? '') === 'remote_confirmed') {
            if ($this->_alreadyRenewed($domain, $name, $years, $found[0], $found[1])) {
                return [];
            }
            $found = null;
        }
        if ($found !== null) {
            return $this->_reconcile($command, $domain, $name, $years, $found[0], $found[1]);
        }

        $record = array_merge([
            'version' => self::PAID_RECORD_VERSION,
            'operation' => $command,
            'domain' => $name,
            'account' => $this->_accountHash(),
            'mode' => $this->_isSandbox() ? 'test' : 'live',
            'op_id' => bin2hex(random_bytes(16)),
            'state' => 'reserved',
            'reserved_at' => gmdate('c', $this->_now()),
            'years' => max(0, $years),
        ], $preflight());
        $key = $this->_recordKey($command, $name);
        $found = $this->_updateRecords($command, static function (array $records) use ($find, $key, $record): array {
            $hit = $find($records);
            if ($hit === null) {
                $records[$key] = $record;
            }

            return [$records, $hit];
        });
        if ($found !== null) {
            return $this->_reconcile($command, $domain, $name, $years, $found[0], $found[1]);
        }
        $this->_log('info', 'Enom ' . $command . ' reserved for ' . $name . ' op=' . $record['op_id']);

        try {
            $data = $this->_makeRequest($command, $params);
            $this->lastFailure = 'reply';
            $this->_assertPaidDone($data, $command);
        } catch (\Throwable $e) {
            if ($e instanceof Registrar_Exception && $this->lastFailure === 'api') {
                $this->_releaseRecord($command, $key, $record['op_id'], 'Enom refused it');

                throw $e;
            }
            $this->_markUnknown($command, $key, $record['op_id'], $e);

            throw new Registrar_Exception(self::MSG_PAID_NOT_CONFIRMED, [':command' => $command, ':domain' => $name]);
        }
        $this->lastFailure = '';
        if ($command === 'Extend') {
            $this->_confirmRenewal($key, $record['op_id'], (string) $this->_firstKey($data, ['OrderID', 'orderid']), 'confirmed');
        } else {
            $this->_releaseRecord($command, $key, $record['op_id'], 'confirmed');
        }

        return $data;
    }

    /**
     * An existing record is never sent again. It is cleared only when Enom shows the order
     * was carried out; otherwise it stays for manual reconciliation.
     *
     * @param array<string, mixed> $record
     *
     * @return array{}
     */
    private function _reconcile(string $command, Registrar_Domain $domain, string $name, int $years, string $key, array $record): array
    {
        $proof = 'no proof';
        try {
            $reserved = strtotime((string) ($record['reserved_at'] ?? $record['time'] ?? ''));
            if ($reserved === false || $reserved > $this->_now() + 86400) {
                $proof = 'no reservation time';
            } elseif ($this->_now() - $reserved > self::PAID_RECORD_MAX_AGE) {
                $proof = 'record older than 30 days';
            } else {
                $recordYears = (int) ($record['years'] ?? $years);
                $proof = match ($command) {
                    'Purchase' => $this->_registrationProof($domain, $reserved, $recordYears),
                    'Extend' => $this->_renewalProof($domain, (string) ($record['expiry_before'] ?? ''), $recordYears),
                    'TP_CreateOrder' => $this->_transferProof($domain, $reserved),
                    default => 'unknown operation',
                };
            }
        } catch (Registrar_Exception $e) {
            $proof = 'lookup failed: ' . $e->getMessage();
        }

        if ($proof !== '') {
            $this->_log(
                'err',
                'Enom ' . $command . ' for ' . $name . ' needs manual reconciliation (' . $proof . '); op='
                . (string) ($record['op_id'] ?? 'legacy') . ' state=' . (string) ($record['state'] ?? 'unknown')
                . ' record=' . $key . ' file=' . $this->pendingPath()
                . '. Check the domain in the Enom account, then remove the record before ordering again.'
            );

            throw new Registrar_Exception(self::MSG_PAID_PENDING, [':command' => $command, ':domain' => $name]);
        }

        $opId = isset($record['op_id']) ? (string) $record['op_id'] : null;
        if ($command === 'Extend') {
            $this->_confirmRenewal($key, $opId, '', 'reconciled from Enom');
        } else {
            $this->_releaseRecord($command, $key, $opId, 'reconciled from Enom');
        }

        return [];
    }

    /**
     * Enom already carried out a renewal of this domain that FOSSBilling may not have recorded.
     *
     * The same renewal again (the host still shows the expiry it renewed from) is answered
     * from Enom without a send. A different one is sent only after the earlier one is recorded.
     * Anything else could be a retry of the same payment after the host stored the new expiry,
     * or a new payment: it stops for manual reconciliation and sends nothing.
     *
     * @param array<string, mixed> $record
     *
     * @return bool true when this call is the renewal Enom already did; false when the earlier one is recorded and cleared
     */
    private function _alreadyRenewed(Registrar_Domain $domain, string $name, int $years, string $key, array $record): bool
    {
        $order = (string) ($record['order_id'] ?? '');
        $trace = 'op=' . (string) ($record['op_id'] ?? 'legacy') . ' order=' . ($order !== '' ? $order : 'unknown') . ' record=' . $key . ' file=' . $this->pendingPath();
        if (hash_equals((string) ($record['renewal_of'] ?? ''), $this->_renewalOf($domain, $years))) {
            try {
                $proof = $this->_renewalProof($domain, (string) ($record['expiry_before'] ?? ''), (int) ($record['years'] ?? $years));
            } catch (Registrar_Exception $e) {
                $proof = 'lookup failed: ' . $e->getMessage();
            }
            if ($proof === '') {
                $this->_log('info', 'Enom Extend for ' . $name . ' already done, not sent again: ' . $trace);

                return true;
            }
            $this->_log('err', 'Enom Extend for ' . $name . ' needs manual reconciliation (' . $proof . '); ' . $trace);

            throw new Registrar_Exception(self::MSG_PAID_PENDING, [':command' => 'Extend', ':domain' => $name]);
        }

        $target = (string) ($record['target'] ?? '');
        $local = $this->_hostExpiry($domain);
        $confirmed = strtotime((string) ($record['confirmed_at'] ?? ''));
        if ($target !== '' && $local !== null && $local >= $target
            && $confirmed !== false && $this->_now() - $confirmed >= self::RENEWAL_RECORDED_AFTER) {
            $this->_releaseRecord('Extend', $key, isset($record['op_id']) ? (string) $record['op_id'] : null, 'recorded by FOSSBilling, expiry ' . $local);

            return false;
        }
        $this->_log(
            'err',
            'Enom Extend for ' . $name . ' needs manual reconciliation: Enom renewed it to ' . ($target !== '' ? $target : 'an unknown date')
            . ' and FOSSBilling has not recorded that renewal (host expiry ' . ($local ?? 'none') . '); ' . $trace
            . '. If the invoice item for that renewal is executed, call confirmRenewalRecorded() or remove the record, then renew again.'
        );

        throw new Registrar_Exception(self::MSG_RENEW_NOT_RECORDED, [':domain' => $name]);
    }

    /**
     * Keep the record of a renewal Enom carried out, with its order and target, until the host records it.
     */
    private function _confirmRenewal(string $key, ?string $opId, string $orderId, string $why): void
    {
        $orderId = preg_match('/^0*[1-9]\d*$/', trim($orderId)) === 1 ? trim($orderId) : '';
        $now = gmdate('c', $this->_now());
        try {
            $this->_updateRecords('Extend', function (array $records) use ($key, $opId, $orderId, $now): array {
                if (isset($records[$key]) && ($opId === null || ($records[$key]['op_id'] ?? null) === $opId)) {
                    $row = $records[$key];
                    $row['state'] = 'remote_confirmed';
                    $row['confirmed_at'] = $now;
                    $row['order_id'] = $orderId !== '' ? $orderId : (string) ($row['order_id'] ?? '');
                    $row['target'] ??= $this->_renewalTarget((string) ($row['expiry_before'] ?? ''), (int) ($row['years'] ?? 0));
                    unset($row['unknown_at'], $row['legacy']);
                    $records[$key] = $row;
                }

                return [$records, null];
            });
            $this->_log('info', 'Enom Extend ' . $why . ', kept until FOSSBilling records it: order=' . ($orderId !== '' ? $orderId : 'unknown') . ' record=' . $key);
        } catch (Registrar_Exception) {
            $this->_log('err', 'Enom Extend ' . $why . ' but the record could not be updated; it stays and blocks the next renewal until reconciled: ' . $key . ' file=' . $this->pendingPath());
        }
    }

    /**
     * The renewal this call asks for: the domain, the expiry FOSSBilling holds before it, and the years.
     */
    private function _renewalOf(Registrar_Domain $domain, int $years): string
    {
        return hash('sha256', $this->_recordKey('Extend', $this->_paidDomain($domain)) . '|' . ($this->_hostExpiry($domain) ?? '') . '|' . max(0, $years));
    }

    /**
     * The expiry date FOSSBilling holds for the domain (Servicedomain::_getD sets it from expires_at), as Y-m-d.
     */
    private function _hostExpiry(Registrar_Domain $domain): ?string
    {
        $time = $domain->getExpirationTime();

        return is_numeric($time) && (int) $time > 0 ? gmdate('Y-m-d', (int) $time) : null;
    }

    private function _renewalTarget(string $before, int $years): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $before, $m) !== 1 || $years < 1) {
            return null;
        }

        return gmdate('Y-m-d', $this->_addYears(gmmktime(12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]), $years));
    }

    private function _now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    /**
     * Purchase proof: GetDomainInfo shows the name registered and paid in this account, with
     * an expiry the ordered years after the reservation (two days either side for time zones).
     */
    private function _registrationProof(Registrar_Domain $domain, int $reserved, int $years): string
    {
        $info = $this->_domainInfo($domain);
        $owned = $this->_ownedHere($info);
        if ($owned !== '') {
            return $owned;
        }
        $expiry = $this->_enomDay((string) $this->_deepKey($info, ['expiration', 'Expiration']));
        if ($expiry === null || $years < 1) {
            return 'no expiry';
        }
        $expected = $this->_addYears(gmmktime(12, 0, 0, (int) gmdate('n', $reserved), (int) gmdate('j', $reserved), (int) gmdate('Y', $reserved)), $years);

        return abs($expiry - $expected) <= 2 * 86400 ? '' : 'expiry ' . gmdate('Y-m-d', $expiry) . ' does not match ' . $years . ' years';
    }

    /**
     * Extend proof: the expiry is at least the requested years after the expiry stored before the send.
     */
    private function _renewalProof(Registrar_Domain $domain, string $before, int $years): string
    {
        $start = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $before, $m) === 1 ? gmmktime(12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]) : false;
        if ($start === false || $years < 1) {
            return 'no expiry stored before the send';
        }
        $info = $this->_domainInfo($domain);
        $owned = $this->_ownedHere($info);
        if ($owned !== '') {
            return $owned;
        }
        $expiry = $this->_enomDay((string) $this->_deepKey($info, ['expiration', 'Expiration']));
        if ($expiry === null) {
            return 'no expiry';
        }

        return $expiry >= $this->_addYears($start, $years) ? '' : 'expiry ' . gmdate('Y-m-d', $expiry) . ' is not ' . $years . ' years after ' . $before;
    }

    /**
     * TP_CreateOrder proof: TP_GetDetailsByDomain lists a non-zero order dated on or after the
     * reservation (one day earlier allowed for Pacific time) with an open or completed status.
     *
     * @see https://api.enom.com/docs/tp_getdetailsbydomain
     */
    private function _transferProof(Registrar_Domain $domain, int $reserved): string
    {
        $data = $this->_makeRequest('TP_GetDetailsByDomain', [
            'SLD' => $domain->getSld(),
            'TLD' => ltrim((string) $domain->getTld(false), '.'),
        ]);
        if (!$this->_isTrue($data['Done'] ?? null)) {
            return 'transfer status not done';
        }
        $lower = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $lower[strtolower($k)] = trim($v);
            }
        }
        $earliest = gmmktime(12, 0, 0, (int) gmdate('n', $reserved), (int) gmdate('j', $reserved), (int) gmdate('Y', $reserved)) - 86400;
        for ($i = 1; isset($lower['orderid' . $i]) && $i <= 500; ++$i) {
            $date = $this->_enomDay($lower['orderdate' . $i] ?? '');
            if (preg_match('/^0*[1-9]\d*$/', $lower['orderid' . $i]) === 1
                && in_array($lower['statusid' . $i] ?? '', self::TRANSFER_OPEN_STATUSES, true)
                && $date !== null && $date >= $earliest) {
                return '';
            }
        }

        return 'no open transfer order since the reservation';
    }

    /**
     * Expiry before Extend, as Y-m-d. Without it the renewal cannot be reconciled, so it is not sent.
     */
    private function _expiryBeforeRenewal(Registrar_Domain $domain): string
    {
        $name = $this->_paidDomain($domain);
        try {
            $expiry = $this->_enomDay((string) $this->_deepKey($this->_domainInfo($domain), ['expiration', 'Expiration']));
        } catch (Registrar_Exception $e) {
            $this->_log('err', 'Enom GetDomainInfo before Extend failed for ' . $name . ': ' . $e->getMessage());
            $expiry = null;
        }
        if ($expiry === null) {
            throw new Registrar_Exception(self::MSG_RENEW_NO_EXPIRY, [':domain' => $name]);
        }

        return gmdate('Y-m-d', $expiry);
    }

    /**
     * @return array<string, mixed>
     */
    private function _domainInfo(Registrar_Domain $domain): array
    {
        return $this->_makeRequest('GetDomainInfo', [
            'SLD' => $domain->getSld(),
            'TLD' => ltrim((string) $domain->getTld(false), '.'),
            'responsetype' => 'xml',
        ]);
    }

    /**
     * @param array<string, mixed> $info
     *
     * @return string '' when the name is registered, paid, and belongs to this login
     */
    private function _ownedHere(array $info): string
    {
        $status = $this->_deepKey($info, ['registrationstatus', 'RegistrationStatus']);
        if ($status === null || strcasecmp(trim($status), 'Registered') !== 0) {
            return 'not registered';
        }
        $owner = $this->_deepKey($info, ['belongs-to', 'Belongs-To']);
        if ($owner === null || strcasecmp(trim($owner), (string) $this->config['uid']) !== 0) {
            return 'not in this account';
        }
        $paid = $this->_deepKey($info, ['purchase-status', 'Purchase-Status']);
        if ($paid !== null && strcasecmp(trim($paid), 'Paid') !== 0) {
            return 'not paid';
        }

        return '';
    }

    /**
     * A strict Enom m/d/Y date as noon UTC of that calendar day.
     */
    private function _enomDay(string $value): ?int
    {
        if (preg_match('/^\s*(\d{1,2})\/(\d{1,2})\/(\d{4})(?:\s|$)/', $value, $m) !== 1 || !checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
            return null;
        }

        return gmmktime(12, 0, 0, (int) $m[1], (int) $m[2], (int) $m[3]);
    }

    /**
     * The same calendar day N years later. 29 February becomes 28 February.
     */
    private function _addYears(int $day, int $years): int
    {
        $y = (int) gmdate('Y', $day) + $years;
        $m = (int) gmdate('n', $day);
        $d = min((int) gmdate('j', $day), (int) gmdate('t', gmmktime(12, 0, 0, $m, 1, $y)));

        return gmmktime(12, 0, 0, $m, $d, $y);
    }

    private function _paidDomain(Registrar_Domain $domain): string
    {
        return strtolower(trim((string) $domain->getSld())) . '.' . strtolower(ltrim(trim((string) $domain->getTld(false)), '.'));
    }

    private function _accountHash(): string
    {
        return hash('sha256', 'enom-account|' . strtolower((string) $this->config['uid']));
    }

    /**
     * The key binds the record to the Enom login, live or test mode, the command and the domain.
     */
    private function _recordKey(string $command, string $name): string
    {
        return hash('sha256', $this->_accountHash() . '|' . ($this->_isSandbox() ? 'test' : 'live') . '|' . strtolower($command) . '|' . $name);
    }

    /**
     * @param array<string, array<string, mixed>> $records
     *
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function _findRecord(array $records, string $command, string $name): ?array
    {
        $key = $this->_recordKey($command, $name);
        if (isset($records[$key])) {
            return [$key, $records[$key]];
        }
        // An older unreleased row has no account or mode, so it blocks every account until reconciled.
        $legacy = strtolower($command) . ':' . $name;
        if (isset($records[$legacy])) {
            return [$legacy, $records[$legacy]];
        }

        return null;
    }

    private function _markUnknown(string $command, string $key, string $opId, \Throwable $error): void
    {
        $this->_log('err', 'Enom ' . $command . ' outcome unknown, record kept: op=' . $opId . ' record=' . $key . ' file=' . $this->pendingPath() . ' (' . $error->getMessage() . ')');
        $now = gmdate('c', $this->_now());
        try {
            $this->_updateRecords($command, static function (array $records) use ($key, $opId, $now): array {
                if (($records[$key]['op_id'] ?? null) === $opId) {
                    $records[$key]['state'] = 'unknown';
                    $records[$key]['unknown_at'] = $now;
                }

                return [$records, null];
            });
        } catch (Registrar_Exception) {
            $this->_log('err', 'Enom ' . $command . ' record could not be marked unknown; it stays reserved: op=' . $opId);
        }
    }

    private function _releaseRecord(string $command, string $key, ?string $opId, string $why): void
    {
        try {
            $this->_updateRecords($command, static function (array $records) use ($key, $opId): array {
                if (isset($records[$key]) && ($opId === null || ($records[$key]['op_id'] ?? null) === $opId)) {
                    unset($records[$key]);
                }

                return [$records, null];
            });
            $this->_log('info', 'Enom ' . $command . ' record cleared (' . $why . '): ' . $key);
        } catch (Registrar_Exception) {
            $this->_log('err', 'Enom ' . $command . ' record could not be cleared (' . $why . '); it blocks the next order for this domain until removed: ' . $key . ' file=' . $this->pendingPath());
        }
    }

    /**
     * Read, change and write the record file under an exclusive lock. The new file is
     * written beside the old one and renamed over it, so a crash leaves the old or the new
     * file, never a partial one. Every failure throws, and the caller sends nothing.
     *
     * @template T
     *
     * @param \Closure(array<string, array<string, mixed>>): array{0: array<string, array<string, mixed>>, 1: T} $change
     *
     * @return T
     */
    private function _updateRecords(string $command, \Closure $change): mixed
    {
        $path = $this->pendingPath();
        $fail = function (string $why) use ($command, $path): Registrar_Exception {
            $this->_log('err', 'Enom paid-order record ' . $why . ': ' . $path);

            return new Registrar_Exception(self::MSG_PAID_RECORD_FAILED, [':command' => $command]);
        };

        $lock = @fopen($path . '.lock', 'c');
        if ($lock === false) {
            throw $fail('lock could not be opened');
        }
        try {
            $deadline = microtime(true) + max(0.0, $this->pendingLockSeconds);
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw $fail('is locked by another order');
                }
                usleep(50000);
            }

            $records = $this->_readRecords($path, $fail);
            [$next, $result] = $change($records);
            if ($next !== $records) {
                $json = json_encode(['version' => self::PAID_RECORD_VERSION, 'records' => (object) $next], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $tmp = $path . '.tmp';
                if (!is_string($json) || @file_put_contents($tmp, $json) !== strlen($json)) {
                    if (is_file($tmp)) {
                        @unlink($tmp);
                    }
                    throw $fail('could not be written');
                }
                if (!@rename($tmp, $path)) {
                    @unlink($tmp);
                    throw $fail('could not be replaced');
                }
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param \Closure(string): Registrar_Exception $fail
     *
     * @return array<string, array<string, mixed>>
     */
    private function _readRecords(string $path, \Closure $fail): array
    {
        clearstatcache(true, $path);
        if (!file_exists($path)) {
            return [];
        }
        $raw = is_file($path) ? @file_get_contents($path) : false;
        if (!is_string($raw)) {
            throw $fail('could not be read');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw $fail('is not valid JSON');
        }
        if (array_key_exists('version', $decoded)) {
            $records = $decoded['records'] ?? null;
            if ($decoded['version'] !== self::PAID_RECORD_VERSION || !is_array($records)) {
                throw $fail('has an unknown layout');
            }
        } else {
            // The unreleased build before this one wrote {"purchase:sld.tld": {...}} after a timeout. Such rows are kept as unknown.
            $records = [];
            foreach ($decoded as $key => $row) {
                if (!is_string($key) || preg_match('/^(?:purchase|extend):[^:]+$/', $key) !== 1 || !is_array($row)) {
                    throw $fail('has an unknown layout');
                }
                $records[$key] = $row + ['state' => 'unknown', 'legacy' => true];
            }
        }
        foreach ($records as $key => $row) {
            if (!is_string($key) || !is_array($row)) {
                throw $fail('has an unknown layout');
            }
        }

        return $records;
    }

    private function pendingPath(): string
    {
        if ($this->pendingFile !== '') {
            return $this->pendingFile;
        }
        $dir = defined('PATH_DATA') ? PATH_DATA : sys_get_temp_dir();

        return $dir . DIRECTORY_SEPARATOR . 'enom-paid-pending.json';
    }

    /**
     * @return array<string, string>
     */
    private function _apiPassword(): string
    {
        $token = trim((string) ($this->config['api_token'] ?? ''));
        if ($token !== '') {
            return $token;
        }

        return trim((string) ($this->config['pw'] ?? ''));
    }

    /**
     * @return array{SLD: string, TLD: string}
     */
    private function _domainSldTldParams(Registrar_Domain $domain): array
    {
        return [
            'SLD' => $domain->getSld(),
            'TLD' => ltrim((string) $domain->getTld(false), '.'),
            'EndUserIP' => $this->_endUserIp(),
        ];
    }

    /**
     * @see https://api.enom.com/docs/getreglock GetRegLock
     */
    private function _readRegLock(Registrar_Domain $domain): ?bool
    {
        try {
            $data = $this->_makeRequest('GetRegLock', $this->_domainSldTldParams($domain));
        } catch (Registrar_Exception $e) {
            $this->_log('warning', 'Enom GetRegLock for ' . $domain->getName() . ': ' . $e->getMessage());

            return null;
        }
        $lock = $this->_firstKey($data, ['reg-lock', 'Reg-Lock', 'RegLock', 'reglock']);
        if ($lock === null) {
            return null;
        }

        return $this->_isTrue($lock);
    }

    private function _syncRegLockToDomain(Registrar_Domain $domain): void
    {
        $locked = $this->_readRegLock($domain);
        if ($locked !== null && method_exists($domain, 'setLocked')) {
            $domain->setLocked($locked);
        }
    }

    /**
     * @see https://api.enom.com/docs/SetRegLock SetRegLock
     */
    private function _setRegLock(Registrar_Domain $domain, bool $unlockRegistrar): void
    {
        $params = array_merge($this->_domainSldTldParams($domain), [
            'UnlockRegistrar' => $unlockRegistrar ? '1' : '0',
        ]);
        $this->_assertDone($this->_makeRequest('SetRegLock', $params), 'SetRegLock');
    }

    /**
     * @return array<string, mixed>
     */
    private function _fetchContactsFlat(Registrar_Domain $domain): array
    {
        return $this->_makeRequest('GetContacts', $this->_domainSldTldParams($domain));
    }

    /**
     * @param array<string, mixed> $existing GetContacts flat response
     */
    private function _registrantIrtpIdentityChanged(array $existing, Registrar_Domain_Contact $next): bool
    {
        [$first, $last] = $this->_splitName((string) $next->getName());
        $nextFirst = trim($first !== '' ? $first : (string) $next->getFirstname());
        $nextLast = trim($last !== '' ? $last : (string) $next->getLastname());
        $oldFirst = trim((string) ($this->_firstKey($existing, ['RegistrantFirstName', 'registrantfirstname']) ?? ''));
        $oldLast = trim((string) ($this->_firstKey($existing, ['RegistrantLastName', 'registrantlastname']) ?? ''));
        if ($oldFirst !== '' && strcasecmp($oldFirst, $nextFirst) !== 0) {
            return true;
        }
        if ($oldLast !== '' && strcasecmp($oldLast, $nextLast) !== 0) {
            return true;
        }
        $nextOrg = trim((string) $next->getCompany());
        $oldOrg = trim((string) ($this->_firstKey($existing, ['RegistrantOrganizationName', 'registrantorganizationname']) ?? ''));
        if ($oldOrg !== '' && strcasecmp($oldOrg, $nextOrg) !== 0) {
            return true;
        }
        $nextEmail = trim((string) $next->getEmail());
        $oldEmail = trim((string) ($this->_firstKey($existing, ['RegistrantEmailAddress', 'registrantemailaddress']) ?? ''));
        if ($oldEmail !== '' && strcasecmp($oldEmail, $nextEmail) !== 0) {
            return true;
        }

        return false;
    }

    private function _assertValidContactPhone(Registrar_Domain_Contact $contact): void
    {
        $formatted = $this->_formatPhone($contact);
        if ($formatted === '' || preg_match('/^\+[0-9]{1,3}\.[0-9]{4,}$/', $formatted) !== 1) {
            throw new Registrar_Exception(self::MSG_CONTACT_PHONE_INVALID);
        }
        $zip = preg_replace('/\D/', '', (string) $contact->getZip()) ?? '';
        $ccDigits = preg_replace('/\D/', '', (string) $contact->getTelCc()) ?? '';
        if ($ccDigits !== '' && $zip !== '' && $zip === $ccDigits) {
            throw new Registrar_Exception('Postal code must not be the phone country code alone');
        }
    }

    /**
     * @return array<string, string>
     */
    private function _contactsCommandParams(string $contactType, Registrar_Domain_Contact $c): array
    {
        $prefix = match ($contactType) {
            'ADMIN' => 'Admin',
            'TECH' => 'Tech',
            default => 'Registrant',
        };
        [$first, $last] = $this->_splitName((string) $c->getName());
        if ($first === '') {
            $first = trim((string) $c->getFirstname());
        }
        if ($last === '') {
            $last = trim((string) $c->getLastname());
        }

        $city = $this->_requiredRegistrant($prefix . ' City', $c->getCity());
        $state = trim((string) $c->getState());
        if ($state === '') {
            $state = $city;
        }
        $country = strtoupper($this->_requiredRegistrant($prefix . ' Country', $c->getCountry()));
        $postal = trim((string) $c->getZip());
        if ($postal === '') {
            if (!in_array($country, self::NO_POSTAL_CODE_COUNTRIES, true)) {
                throw new Registrar_Exception($prefix . ' PostalCode is required');
            }
            $postal = self::POSTAL_CODE_NONE;
        }

        $org = trim((string) $c->getCompany());
        if ($org === '') {
            $org = trim($first . ' ' . $last);
        }

        $params = [
            'ContactType' => $contactType,
            $prefix . 'FirstName' => $this->_requiredRegistrant($prefix . ' FirstName', $first),
            $prefix . 'LastName' => $this->_requiredRegistrant($prefix . ' LastName', $last),
            $prefix . 'OrganizationName' => $org,
            $prefix . 'EmailAddress' => $this->_requiredRegistrant($prefix . ' EmailAddress', $c->getEmail()),
            $prefix . 'Address1' => $this->_requiredRegistrant($prefix . ' Address1', $c->getAddress1()),
            $prefix . 'City' => $city,
            $prefix . 'StateProvince' => $state,
            $prefix . 'PostalCode' => $postal,
            $prefix . 'Country' => $country,
            $prefix . 'Phone' => $this->_requiredRegistrant($prefix . ' Phone', $this->_formatPhone($c)),
        ];
        if (method_exists($c, 'getAddress2')) {
            $this->_putIfPresent($params, $prefix . 'Address2', $c->getAddress2());
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $flat
     */
    private function _applyContactsFromEnom(Registrar_Domain $domain, array $flat): void
    {
        $registrant = $this->_contactFromEnomFlat($flat, 'Registrant');
        if ($registrant !== null) {
            $domain->setContactRegistrar($registrant);
            $domain->setContactAdmin($registrant);
            $domain->setContactTech($registrant);
            $domain->setContactBilling($registrant);
        }
    }

    /**
     * @param array<string, mixed> $flat
     */
    private function _contactFromEnomFlat(array $flat, string $prefix): ?Registrar_Domain_Contact
    {
        $first = $this->_firstKey($flat, [$prefix . 'FirstName', strtolower($prefix) . 'firstname']);
        $last = $this->_firstKey($flat, [$prefix . 'LastName', strtolower($prefix) . 'lastname']);
        if ($first === null && $last === null) {
            return null;
        }
        $contact = new Registrar_Domain_Contact();
        $contact
            ->setFirstname(trim((string) ($first ?? '')))
            ->setLastname(trim((string) ($last ?? '')))
            ->setName(trim((string) ($first ?? '')) . ' ' . trim((string) ($last ?? '')))
            ->setEmail((string) ($this->_firstKey($flat, [$prefix . 'EmailAddress', strtolower($prefix) . 'emailaddress']) ?? ''))
            ->setAddress1((string) ($this->_firstKey($flat, [$prefix . 'Address1', strtolower($prefix) . 'address1']) ?? ''))
            ->setCity((string) ($this->_firstKey($flat, [$prefix . 'City', strtolower($prefix) . 'city']) ?? ''))
            ->setState((string) ($this->_firstKey($flat, [$prefix . 'StateProvince', strtolower($prefix) . 'stateprovince']) ?? ''))
            ->setZip((string) ($this->_firstKey($flat, [$prefix . 'PostalCode', strtolower($prefix) . 'postalcode']) ?? ''))
            ->setCountry((string) ($this->_firstKey($flat, [$prefix . 'Country', strtolower($prefix) . 'country']) ?? ''));
        $phone = (string) ($this->_firstKey($flat, [$prefix . 'Phone', strtolower($prefix) . 'phone']) ?? '');
        if (str_contains($phone, '.')) {
            [$cc, $num] = explode('.', ltrim($phone, '+'), 2);
            $contact->setTelCc($cc)->setTel($num);
        } else {
            $contact->setTel($phone);
        }

        return $contact;
    }

    private function _registrantParams(Registrar_Domain_Contact $c): array
    {
        [$first, $last] = $this->_splitName((string) $c->getName());

        $city = $this->_requiredRegistrant('City', $c->getCity());
        $state = trim((string) $c->getState());
        if ($state === '') {
            $state = $city;
            $this->_log('info', 'Enom registrant StateProvince was derived from the client city');
        }
        $country = strtoupper($this->_requiredRegistrant('Country', $c->getCountry()));
        $postal = trim((string) $c->getZip());
        if ($postal === '') {
            if (!in_array($country, self::NO_POSTAL_CODE_COUNTRIES, true)) {
                throw new Registrar_Exception('Registrant PostalCode is required');
            }
            $postal = self::POSTAL_CODE_NONE;
        }

        return [
            'RegistrantFirstName' => $this->_requiredRegistrant('FirstName', $first),
            'RegistrantLastName' => $this->_requiredRegistrant('LastName', $last),
            'RegistrantEmailAddress' => $this->_requiredRegistrant('EmailAddress', $c->getEmail()),
            'RegistrantAddress1' => $this->_requiredRegistrant('Address1', $c->getAddress1()),
            'RegistrantCity' => $city,
            'RegistrantStateProvince' => $state,
            'RegistrantPostalCode' => $postal,
            'RegistrantCountry' => $country,
            'RegistrantPhone' => $this->_requiredRegistrant('Phone', $this->_formatPhone($c)),
        ];
    }

    /**
     * A transfer sends the registrant block only when every core field is already present.
     * An incomplete profile sends none, so Enom is not given a partial contact.
     *
     * @return array<string, string>
     */
    private function _transferRegistrantParams(Registrar_Domain_Contact $c): array
    {
        [$first, $last] = $this->_splitName((string) $c->getName());
        $params = [
            'RegistrantFirstName' => trim($first),
            'RegistrantLastName' => trim($last),
            'RegistrantEmailAddress' => trim((string) $c->getEmail()),
            'RegistrantAddress1' => trim((string) $c->getAddress1()),
            'RegistrantCity' => trim((string) $c->getCity()),
            'RegistrantStateProvince' => trim((string) $c->getState()),
            'RegistrantPostalCode' => trim((string) $c->getZip()),
            'RegistrantCountry' => strtoupper(trim((string) $c->getCountry())),
            'RegistrantPhone' => trim($this->_formatPhone($c)),
        ];
        foreach ($params as $value) {
            if ($value === '') {
                return [];
            }
        }
        if (method_exists($c, 'getAddress2')) {
            $this->_putIfPresent($params, 'RegistrantAddress2', $c->getAddress2());
        }
        if (method_exists($c, 'getCompany')) {
            $this->_putIfPresent($params, 'RegistrantOrganizationName', $c->getCompany());
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _transferOrderId(array $data): string
    {
        $id = $this->_firstKey($data, ['TransferOrderID', 'transferorderid', 'OrderID']);
        if ($id === null) {
            $id = $this->_deepKey($data, ['transferorderid', 'TransferOrderID', 'OrderID']);
        }

        return $id ?? '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _transferAwaitingConsent(array $data): bool
    {
        return $this->_treeEquals($data, ['statusid', 'StatusID'], '100')
            || $this->_treeEquals($data, ['statusdesc', 'StatusDesc'], 'Pending consent');
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $keys
     */
    private function _treeEquals(array $data, array $keys, string $expected): bool
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, $keys, true) && is_scalar($value) && strcasecmp((string) $value, $expected) === 0) {
                return true;
            }
            if (is_array($value) && $this->_treeEquals($value, $keys, $expected)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $params
     */
    private function _putIfPresent(array &$params, string $key, ?string $value): void
    {
        $value = trim((string) $value);
        if ($value !== '') {
            $params[$key] = $value;
        }
    }

    private function _requiredRegistrant(string $field, ?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            throw new Registrar_Exception('Registrant ' . $field . ' is required');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _applyNameservers(Registrar_Domain $domain, array $data): void
    {
        $hosts = $this->_nameserversFromDomainInfo($data);
        if ($hosts === []) {
            for ($i = 1; $i <= 4; ++$i) {
                $value = $data['NS' . $i] ?? null;
                if (is_string($value) && $value !== '') {
                    $hosts[] = $value;
                }
            }
        }
        // Fewer than two is not a usable delegation: the reply is missing or incomplete, so the
        // set already on the domain stays. Otherwise Enom's set replaces it, and unused slots are cleared.
        if (count($hosts) < 2) {
            return;
        }
        for ($slot = 1; $slot <= 4; ++$slot) {
            $setter = 'setNs' . $slot;
            if (method_exists($domain, $setter)) {
                $domain->{$setter}($hosts[$slot - 1] ?? null);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function _nameserversFromDomainInfo(array $data): array
    {
        $blocks = [];
        if (isset($data['services']) && is_array($data['services'])) {
            $blocks[] = $data['services'];
        }
        foreach (['GetDomainInfo', 'getdomaininfo'] as $key) {
            if (isset($data[$key]['services']) && is_array($data[$key]['services'])) {
                $blocks[] = $data[$key]['services'];
            }
        }
        $hosts = [];
        foreach ($blocks as $services) {
            $hosts = array_merge($hosts, $this->_hostsFromServiceEntries($services));
        }

        return $hosts;
    }

    /**
     * @param array<string, mixed> $services
     *
     * @return list<string>
     */
    private function _hostsFromServiceEntries(array $services): array
    {
        $entries = $services['entry'] ?? null;
        if (!is_array($entries)) {
            return [];
        }
        if (isset($entries['@attributes']) || isset($entries['configuration']) || isset($entries['name'])) {
            $entries = [$entries];
        }
        $hosts = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = $entry['name'] ?? ($entry['@attributes']['name'] ?? '');
            if ($name !== 'dnsserver') {
                continue;
            }
            $dns = $entry['configuration']['dns'] ?? null;
            if (is_string($dns) && $dns !== '') {
                $hosts[] = $dns;
            } elseif (is_array($dns)) {
                foreach ($dns as $item) {
                    if (is_string($item) && $item !== '') {
                        $hosts[] = $item;
                    }
                }
            }
        }

        return $hosts;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function _splitName(string $full): array
    {
        $full = trim($full);
        if ($full === '') {
            return ['', ''];
        }
        $parts = preg_split('/\s+/', $full, 2);

        return [
            $parts[0],
            $parts[1] ?? $parts[0],
        ];
    }

    private function _formatPhone(Registrar_Domain_Contact $c): string
    {
        $cc = trim((string) $c->getTelCc());
        $tel = preg_replace('/[^0-9+]/', '', (string) $c->getTel()) ?? '';
        if ($cc !== '' && $tel !== '') {
            return '+' . ltrim($cc, '+') . '.' . ltrim($tel, '+');
        }

        return $tel;
    }

    /**
     * @return array<string, string> NS1..NS4 for Enom
     *
     * Empty slots are omitted. Enom documents an empty NS1 as "no name servers", so
     * padding the request with NS3=/NS4= is at best ignored and at worst rejected by
     * registries that validate the value.
     */
    private function _nameserverParams(Registrar_Domain $domain): array
    {
        $out = [];
        $list = array_filter(
            [
                $domain->getNs1(),
                $domain->getNs2(),
                $domain->getNs3(),
                $domain->getNs4(),
            ],
            static fn ($v) => is_string($v) && $v !== ''
        );
        $list = array_values($list);
        foreach (array_slice($list, 0, 4) as $index => $host) {
            $out['NS' . ($index + 1)] = $host;
        }

        return $out;
    }

    /**
     * Enom dates look like 11/6/2027 or 11/6/2027 7:34:00 PM. The clock time is
     * not a UTC instant. Noon UTC keeps that calendar day in the billing timezone.
     */
    private function _enomCalendarTime(string $value): ?int
    {
        $value = trim($value);
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})\b/', $value, $match) === 1) {
            $month = (int) $match[1];
            $day = (int) $match[2];
            $year = (int) $match[3];
            if (!checkdate($month, $day, $year)) {
                return null;
            }

            return gmmktime(12, 0, 0, $month, $day, $year);
        }

        $parsed = strtotime($value);

        return $parsed === false ? null : $parsed;
    }

    private function _endUserIp(): string
    {
        $cli = \PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg';
        $remote = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!$cli && is_string($remote) && $remote !== '') {
            return $remote;
        }
        $configured = trim((string) ($this->config['end_user_ip'] ?? ''));
        if ($configured === '') {
            throw new Registrar_Exception('EndUserIP is required when Enom runs from cron or the command line');
        }

        return $configured;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _deepKey(array $data, array $keys): ?string
    {
        $found = $this->_firstKey($data, $keys);
        if ($found !== null) {
            return $found;
        }
        foreach ($data as $v) {
            if (is_array($v)) {
                $found = $this->_deepKey($v, $keys);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _scalarEnomKey(array $data, array $keys): ?string
    {
        $found = $this->_deepKey($data, $keys);
        if ($found !== null) {
            return $found;
        }
        $lower = array_map('strtolower', $keys);
        foreach ($data as $k => $v) {
            if (!is_string($k) || !in_array(strtolower($k), $lower, true)) {
                continue;
            }
            if (is_bool($v)) {
                return $v ? 'true' : 'false';
            }
            if (is_string($v) || is_numeric($v)) {
                return (string) $v;
            }
        }
        foreach ($keys as $base) {
            if ($base === '') {
                continue;
            }
            foreach ($data as $k => $v) {
                if (!is_scalar($v) || !is_string($k)) {
                    continue;
                }
                if (preg_match('/^' . preg_quote($base, '/') . '\d*$/i', $k) === 1) {
                    return (string) $v;
                }
            }
        }
        foreach ($data as $v) {
            if (is_array($v)) {
                $found = $this->_scalarEnomKey($v, $keys);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $rows
     */
    private function _collectSslCertificateRows(array $data, array &$rows): void
    {
        $row = $this->_sslRowFromEnomPayload($data);
        if ($row['cert_id'] > 0) {
            $rows[] = $row;
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $this->_collectSslCertificateRows($value, $rows);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private function _indexedSslCertificateRows(array $data): array
    {
        $buckets = [];
        $stringFields = ['domain_name', 'order_date', 'expiration_date', 'prod_desc'];
        $patterns = [
            'cert_id' => '/^CertID(\d*)$/i',
            'order_id' => '/^OrderID(\d*)$/i',
            'domain_name' => '/^DomainName(\d*)$/i',
            'cert_status_id' => '/^CertStatusID(\d*)$/i',
            'order_date' => '/^OrderDate(\d*)$/i',
            'expiration_date' => '/^ExpirationDate(\d*)$/i',
            'prod_type' => '/^ProdType(\d*)$/i',
            'prod_desc' => '/^ProdDesc(\d*)$/i',
        ];
        foreach ($data as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $keyStr = (string) $key;
            foreach ($patterns as $field => $pattern) {
                if (preg_match($pattern, $keyStr, $m) !== 1) {
                    continue;
                }
                $idx = $m[1] === '' ? '0' : $m[1];
                if (!isset($buckets[$idx])) {
                    $buckets[$idx] = $this->_emptySslCertRow();
                }
                if (in_array($field, $stringFields, true)) {
                    $buckets[$idx][$field] = trim((string) $value);
                } else {
                    $buckets[$idx][$field] = (int) trim((string) $value);
                }
            }
        }

        return array_values($buckets);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{cert_id: int, order_id: int, domain_name: string, cert_status_id: int, order_date: string, expiration_date: string, prod_type: int, prod_desc: string}
     */
    private function _sslRowFromEnomPayload(array $data): array
    {
        $certRaw = $this->_scalarEnomKey($data, ['CertID']);
        $certId = $certRaw !== null ? (int) trim($certRaw) : 0;
        $orderRaw = $this->_scalarEnomKey($data, ['OrderID']);
        $statusRaw = $this->_scalarEnomKey($data, ['CertStatusID']);
        $domainRaw = $this->_scalarEnomKey($data, ['DomainName']);
        $orderDate = $this->_scalarEnomKey($data, ['OrderDate']) ?? '';
        $expiration = $this->_scalarEnomKey($data, ['ExpirationDate']) ?? '';
        $prodType = $this->_scalarEnomKey($data, ['ProdType']);
        $prodDesc = $this->_scalarEnomKey($data, ['ProdDesc']) ?? '';

        return $this->_normalizeSslCertRow([
            'cert_id' => $certId,
            'order_id' => $orderRaw !== null ? (int) trim($orderRaw) : 0,
            'domain_name' => $domainRaw !== null ? trim($domainRaw) : '',
            'cert_status_id' => $statusRaw !== null ? (int) trim($statusRaw) : 0,
            'order_date' => trim($orderDate),
            'expiration_date' => trim($expiration),
            'prod_type' => $prodType !== null ? (int) trim($prodType) : 0,
            'prod_desc' => trim($prodDesc),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{cert_id: int, order_id: int, domain_name: string, cert_status_id: int, order_date: string, expiration_date: string, prod_type: int, prod_desc: string}
     */
    private function _normalizeSslCertRow(array $row): array
    {
        $base = $this->_emptySslCertRow();

        return array_merge($base, [
            'cert_id' => (int) ($row['cert_id'] ?? 0),
            'order_id' => (int) ($row['order_id'] ?? 0),
            'domain_name' => trim((string) ($row['domain_name'] ?? '')),
            'cert_status_id' => (int) ($row['cert_status_id'] ?? 0),
            'order_date' => trim((string) ($row['order_date'] ?? '')),
            'expiration_date' => trim((string) ($row['expiration_date'] ?? '')),
            'prod_type' => (int) ($row['prod_type'] ?? 0),
            'prod_desc' => trim((string) ($row['prod_desc'] ?? '')),
        ]);
    }

    /**
     * @return array{cert_id: int, order_id: int, domain_name: string, cert_status_id: int, order_date: string, expiration_date: string, prod_type: int, prod_desc: string}
     */
    private function _emptySslCertRow(): array
    {
        return [
            'cert_id' => 0,
            'order_id' => 0,
            'domain_name' => '',
            'cert_status_id' => 0,
            'order_date' => '',
            'expiration_date' => '',
            'prod_type' => 0,
            'prod_desc' => '',
        ];
    }

    /**
     * @param array<string, scalar|null> $filters
     * @param list<array<string, mixed>> $rows
     */
    private function _logSslCertLookup(string $context, array $filters, array $rows): void
    {
        $ids = [];
        foreach ($rows as $row) {
            if (!empty($row['cert_id'])) {
                $ids[] = (string) $row['cert_id'];
            }
        }
        $msg = 'Enom SSL CertGetCerts ' . $context
            . ' filters=' . json_encode($filters)
            . ' count=' . count($rows)
            . ' cert_ids=' . implode(',', array_slice($ids, 0, 25));
        $this->_log(count($rows) === 0 ? 'warning' : 'info', $msg);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _logSslResponseFailure(string $command, array $data): void
    {
        $parts = ['Enom SSL API failure command=' . $command];
        $errCount = $this->_scalarEnomKey($data, ['ErrCount', 'ErrorCount']);
        if ($errCount !== null) {
            $parts[] = 'ErrCount=' . $errCount;
        }
        for ($i = 1; $i <= 5; ++$i) {
            $err = $this->_scalarEnomKey($data, ['Err' . $i]);
            if ($err !== null) {
                $parts[] = 'Err' . $i . '=' . $err;
            }
        }
        $responseNo = $this->_scalarEnomKey($data, ['ResponseNumber', 'RRPCode']);
        if ($responseNo !== null) {
            $parts[] = 'ResponseNumber=' . $responseNo;
        }
        $keys = array_keys($data);
        sort($keys, SORT_STRING);
        $parts[] = 'keys=' . implode(',', array_slice($keys, 0, 48));
        foreach (['CertID', 'OrderID', 'CertStatusID', 'TotalRecords', 'Done'] as $hint) {
            $val = $this->_scalarEnomKey($data, [$hint]);
            if ($val !== null) {
                $parts[] = $hint . '=' . $val;
            }
        }
        $this->_log('err', implode(' ', $parts));
    }

    private function _firstKey(array $data, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (isset($data[$k]) && is_bool($data[$k])) {
                return $data[$k] ? 'true' : 'false';
            }
            if (isset($data[$k]) && (is_string($data[$k]) || is_numeric($data[$k]))) {
                return (string) $data[$k];
            }
        }

        return null;
    }

    private function _redactUrl(string $url): string
    {
        $parts = @parse_url($url);
        if (!is_array($parts) || empty($parts['query'])) {
            return $url;
        }
        parse_str($parts['query'], $q);
        if (isset($q['PW'])) {
            $q['PW'] = '***';
        }
        if (isset($q['pw'])) {
            $q['pw'] = '***';
        }

        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $path = $parts['path'] ?? '';

        return $scheme . '://' . $host . $path . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }
}
