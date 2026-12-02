<?php

declare(strict_types=1);

/**
 * Enom (Tucows / OpenSRS) reseller registrar adapter — HTTP POST to interface.asp.
 *
 * Copy into your FOSSBilling install as:
 *   src/library/Registrar/Adapter/Enom.php
 * Class name must be {@see Registrar_Adapter_Enom} (file Enom.php).
 *
 * Enom’s default reply is key=value text (often preceded by `;URL Interface` comments),
 * not JSON. This adapter accepts text, XML, HTML, and JSON. Admin test: GetBalance.
 *
 * @see https://www.enom.com/API/docs/
 */
class Registrar_Adapter_Enom extends Registrar_AdapterAbstract
{
    public const ADAPTER_BUILD = '2026-12-03-enom-1.0.5';

    /** @var list<string> */
    private const WRITE_COMMANDS = ['Purchase', 'Extend', 'TP_CreateOrder', 'ModifyNS'];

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

    /** @var array<string, mixed> */
    private array $config = [
        'uid' => '',
        'pw' => '',
        'sandbox' => false,
        'end_user_ip' => '',
        'premium_contact_url' => '',
    ];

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

        if (isset($options['pw']) && is_string($options['pw']) && strlen(trim($options['pw'])) > 0) {
            $this->config['pw'] = trim($options['pw']);
        } else {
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
            'label' => 'Manages domains via the Enom reseller API. Use FOSSBilling test mode for the OTE host.',
            'form' => [
                'uid' => [
                    'text',
                    [
                        'label' => 'Enom UID',
                        'description' => 'Enom reseller account ID (login username)',
                        'required' => true,
                    ],
                ],
                'pw' => [
                    'password',
                    [
                        'label' => 'Enom API token',
                        'description' => 'Enom API token (the pw parameter). Never logged or returned in errors.',
                        'required' => true,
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
            $available = (int) $code === 210;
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
            return (int) $code !== 210;
        }
        $flag = $this->_firstKey($data, ['Available', 'Available1']);

        return $flag !== null && !filter_var($flag, FILTER_VALIDATE_BOOLEAN);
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
            $this->getLog()->warning(
                'Enom Purchase nameserver count for ' . $domain->getName() . ': ' . count($ns)
            );
        } else {
            $params = array_merge($params, $ns);
        }

        if ($this->resumePaid('Purchase', $params)) {
            return true;
        }
        $this->_refusePremium($domain, 'Purchase');
        $this->_assertDone($this->_makeRequest('Purchase', $params), 'Purchase');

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
        $this->_refusePremium($domain, 'TP_CreateOrder');
        $data = $this->_makeRequest('TP_CreateOrder', $params);
        $orderId = $this->_transferOrderId($data);
        if ($this->_transferAwaitingConsent($data)) {
            $this->getLog()->info('Enom TP_CreateOrder pending consent id=' . $orderId);
            return true;
        }
        $this->_assertDone($data, 'TP_CreateOrder');
        if ($orderId !== '') {
            $this->getLog()->info('Enom TP_CreateOrder id=' . $orderId);
        }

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
        if ($this->resumePaid('Extend', $extend)) {
            return true;
        }
        $this->_assertDone($this->_makeRequest('Extend', $extend), 'Extend');

        return true;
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
     * Only the documented GetAuthCode command is used. Enom does not expose the auth
     * code over the API for every account or TLD. The client sees a support message.
     * The domain name, the provider error, and the staff hint stay in the log.
     */
    public function getEpp(Registrar_Domain $domain): string
    {
        $clientMessage = 'The transfer (auth) code could not be retrieved automatically. Please contact support to receive it.';

        try {
            $data = $this->_makeRequest('GetAuthCode', [
                'SLD' => $domain->getSld(),
                'TLD' => ltrim((string) $domain->getTld(false), '.'),
                'EndUserIP' => $this->_endUserIp(),
            ]);
        } catch (Registrar_Exception $e) {
            $this->getLog()->warning(
                'Enom GetAuthCode failed for ' . $domain->getName() . ': ' . $e->getMessage()
                . '. Retrieve it in the Enom control panel or send it with SynchAuthInfo.'
            );

            throw new Registrar_Exception($clientMessage, null, 3004);
        }

        $auth = $this->_firstKey($data, ['AuthCode', 'AuthInfo', 'authinfo', 'GetAuthCode']);
        if (is_string($auth) && trim($auth) !== '') {
            return trim($auth);
        }

        $this->getLog()->warning(
            'Enom GetAuthCode returned no auth code for ' . $domain->getName()
            . '. Retrieve it in the Enom control panel or send it with SynchAuthInfo.'
        );

        throw new Registrar_Exception($clientMessage, null, 3004);
    }

    /**
     * Reseller accounts cannot delete domains via this API surface.
     */
    public function deleteDomain(Registrar_Domain $domain): bool
    {
        throw new Registrar_Exception('Domain deletion is not supported by the Enom reseller API adapter');
    }

    public function modifyContact(Registrar_Domain $domain): bool
    {
        throw new Registrar_Exception('Contact updates via Enom API are not implemented in this adapter');
    }

    public function enablePrivacyProtection(Registrar_Domain $domain): bool
    {
        throw new Registrar_Exception('WHOIS privacy is not implemented in this Enom adapter');
    }

    public function disablePrivacyProtection(Registrar_Domain $domain): bool
    {
        throw new Registrar_Exception('WHOIS privacy is not implemented in this Enom adapter');
    }

    public function lock(Registrar_Domain $domain): bool
    {
        throw new Registrar_Exception('Registry lock via Enom API is not implemented in this adapter');
    }

    public function unlock(Registrar_Domain $domain): bool
    {
        throw new Registrar_Exception('Registry unlock via Enom API is not implemented in this adapter');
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
        $base = $this->_apiBaseUrl();

        $query = array_merge(
            [
                'command' => $command,
                'uid' => $this->config['uid'],
                'pw' => $this->config['pw'],
                'responsetype' => 'text',
            ],
            $params
        );

        $host = parse_url($base, PHP_URL_HOST);
        $this->getLog()->debug('Enom API [' . self::ADAPTER_BUILD . '] POST ' . $command . ' host=' . (is_string($host) ? $host : ''));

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
            $this->getLog()->err('Enom HTTP error: ' . $e->getMessage());
            throw new Registrar_Exception('Enom HTTP request failed');
        } catch (\Throwable $e) {
            if ($this->paidCommandTimedOut($command, $e)) {
                $this->notePaidTimeout($command, $params);
            }
            $this->getLog()->err('Enom transport error: ' . $e->getMessage());
            throw new Registrar_Exception('Enom request failed');
        }

        $status = (int) ($this->lastHttpMeta['http_status'] ?? 0);
        if ($status < 200 || $status >= 300) {
            $this->getLog()->err('Enom HTTP status ' . $status . ' for ' . $command);
            throw new Registrar_Exception('Enom HTTP request failed');
        }

        $flat = $this->_parseEnomBody($body);

        if (!is_array($flat) || !array_key_exists('ErrCount', $flat)) {
            $this->getLog()->err('Enom unexpected response: ' . ($this->lastHttpMeta['body_snippet'] ?? $this->_bodySnippet($body)));
            throw new Registrar_Exception('unexpected response: check credentials / IP allow-list / WAF');
        }

        $errCount = (int) $flat['ErrCount'];
        if ($errCount > 0) {
            $msg = $this->_enomErrorMessage($flat);
            $this->getLog()->err('Enom API error: ' . $msg);
            throw new Registrar_Exception($msg);
        }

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
    private function _parseEnomBody(string $body): array
    {
        $snippet = $this->_bodySnippet($body);
        $this->lastHttpMeta['body_snippet'] = $snippet;

        $normalized = $this->_normalizeEnomBody($body);

        $decoded = json_decode($normalized, true);
        if (is_array($decoded)) {
            $this->lastHttpMeta['parsed_as'] = 'json';

            return $this->_flattenEnom($decoded);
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
        $this->getLog()->err(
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
    private function _enomErrorMessage(array $flat): string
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
        if ($msg === '') {
            $msg = 'Enom API reported an error';
        }

        return $msg;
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

    private function _redactSecrets(string $s): string
    {
        $s = preg_replace('/([?&](?:PW|pw|Password|password)=)[^&\s]*/i', '$1***', $s) ?? $s;

        return $s;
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
        if (isset($data['RRPCode']) && $data['RRPCode'] !== '') {
            $code = (int) $data['RRPCode'];
            if (!in_array($code, [200, 210, 1300], true)) {
                throw new Registrar_Exception($action . ' was refused');
            }
            $rrpOk = true;
            if ($code === 1300) {
                $orderId = $this->_firstKey($data, ['OrderID', 'orderid']);
                $this->getLog()->info('Enom ' . $action . ' queued RRPCode=1300 order=' . (string) $orderId);
            }
        }
        if (in_array($action, self::WRITE_COMMANDS, true) && !$doneOk && !$rrpOk) {
            if ($action === 'TP_CreateOrder' && $this->_transferOrderId($data) !== '') {
                return;
            }
            throw new Registrar_Exception($action . ' was not completed');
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
        if ($this->_firstKey($data, ['RRPCode', 'RRPCode1', 'Available', 'Available1']) === null) {
            $this->getLog()->err('Enom Check before ' . $command . ' for ' . $domain->getName() . ' had no result code');

            throw new Registrar_Exception('The premium status of this domain could not be confirmed. Please contact support.');
        }
        if ($this->_isPremium($data)) {
            $this->_logPremium($domain, $data, $command);

            throw $this->_premiumException();
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _logPremium(Registrar_Domain $domain, array $data, string $command): void
    {
        $price = $this->_deepKey($data, ['PremiumPrice', 'ExpectedCustomerSuppliedPrice', 'Registration']);
        $this->getLog()->warning(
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

    private function paidCommandTimedOut(string $command, \Throwable $error): bool
    {
        if (!in_array($command, ['Purchase', 'Extend'], true)) {
            return false;
        }
        $message = strtolower($error->getMessage());

        return str_contains($message, 'timeout') || str_contains($message, 'timed out');
    }

    /**
     * @param array<string, scalar|null> $params
     */
    private function notePaidTimeout(string $command, array $params): void
    {
        try {
            $info = $this->_makeRequest('GetDomainInfo', [
                'SLD' => (string) ($params['SLD'] ?? ''),
                'TLD' => (string) ($params['TLD'] ?? ''),
            ]);
        } catch (\Throwable) {
            $this->savePending($command, $params, '');
            $this->getLog()->err('Enom ' . $command . ' timed out and GetDomainInfo failed');

            return;
        }
        $orderId = $this->_firstKey($info, ['OrderID', 'orderid']);
        $known = $orderId !== null && $orderId !== '' ? (string) $orderId : '';
        $this->savePending($command, $params, $known);
        if ($known !== '') {
            $this->getLog()->err('Enom ' . $command . ' timed out; OrderID=' . $known);

            return;
        }
        $this->getLog()->err('Enom ' . $command . ' timed out; GetDomainInfo returned no OrderID');
    }

    /**
     * A timed-out Purchase or Extend is recorded before the error is thrown.
     * The next attempt reads that marker and asks GetDomainInfo. It does not send the paid command again.
     *
     * @param array<string, scalar|null> $params
     */
    private function resumePaid(string $command, array $params): bool
    {
        if ($this->findPending($command, $params) === null) {
            return false;
        }
        $info = $this->_makeRequest('GetDomainInfo', [
            'SLD' => (string) ($params['SLD'] ?? ''),
            'TLD' => (string) ($params['TLD'] ?? ''),
        ]);
        $orderId = $this->_firstKey($info, ['OrderID', 'orderid']);
        if ($orderId !== null && $orderId !== '') {
            $this->clearPending($command, $params);

            return true;
        }
        throw new Registrar_Exception('Enom ' . $command . ' is still pending and was not submitted again');
    }

    /**
     * @param array<string, scalar|null> $params
     */
    private function savePending(string $command, array $params, string $orderId): void
    {
        $rows = $this->readPending();
        $rows[$this->pendingKey($command, $params)] = [
            'domain' => strtolower((string) ($params['SLD'] ?? '')) . '.' . strtolower((string) ($params['TLD'] ?? '')),
            'operation' => $command,
            'order_id' => $orderId,
            'time' => gmdate('c'),
        ];
        $this->writePending($rows);
    }

    /**
     * @param array<string, scalar|null> $params
     * @return array<string, string>|null
     */
    private function findPending(string $command, array $params): ?array
    {
        $row = $this->readPending()[$this->pendingKey($command, $params)] ?? null;

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, scalar|null> $params
     */
    private function clearPending(string $command, array $params): void
    {
        $rows = $this->readPending();
        unset($rows[$this->pendingKey($command, $params)]);
        $this->writePending($rows);
    }

    /**
     * @param array<string, scalar|null> $params
     */
    private function pendingKey(string $command, array $params): string
    {
        return strtolower($command) . ':' . strtolower((string) ($params['SLD'] ?? '')) . '.' . strtolower((string) ($params['TLD'] ?? ''));
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function readPending(): array
    {
        $path = $this->pendingPath();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, array<string, string>> $rows
     */
    private function writePending(array $rows): void
    {
        file_put_contents($this->pendingPath(), json_encode($rows, JSON_THROW_ON_ERROR));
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
    private function _registrantParams(Registrar_Domain_Contact $c): array
    {
        [$first, $last] = $this->_splitName((string) $c->getName());

        $city = $this->_requiredRegistrant('City', $c->getCity());
        $state = trim((string) $c->getState());
        if ($state === '') {
            $state = $city;
            $this->getLog()->info('Enom registrant StateProvince was derived from the client city');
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
        foreach ($hosts as $index => $host) {
            $slot = $index + 1;
            if ($slot > 4) {
                break;
            }
            $setter = 'setNs' . $slot;
            if (method_exists($domain, $setter)) {
                $domain->{$setter}($host);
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

    private function _firstKey(array $data, array $keys): ?string
    {
        foreach ($keys as $k) {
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
