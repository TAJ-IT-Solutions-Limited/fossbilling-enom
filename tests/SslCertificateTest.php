<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeEnomClient.php';

final class SslCertificateTest extends TestCase
{
    private function adapter(FakeEnomClient $client): Registrar_Adapter_Enom
    {
        $adapter = new Registrar_Adapter_Enom([
            'uid' => 'fixture-user',
            'pw' => 'fixture-pass',
            'end_user_ip' => '203.0.113.10',
        ]);
        $adapter->setHttpClient($client);

        return $adapter;
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/enom-docs/' . $name);
    }

    public function testGetSslProductCostUsesPeGetProductPrice(): void
    {
        $client = new FakeEnomClient([$this->fixture('ssl-pe-essential-price.txt')]);
        $adapter = $this->adapter($client);
        $this->assertSame('9.50', $adapter->getSslProductCost('Certificate-Comodo-Essential'));
        $this->assertSame('PE_GetProductPrice', $client->calls[0][2]['body']['command'] ?? null);
        $this->assertSame('211', (string) ($client->calls[0][2]['body']['ProductType'] ?? ''));
    }

    public function testPurchaseSslCertificateReturnsCertAndOrderIds(): void
    {
        $client = new FakeEnomClient([$this->fixture('ssl-purchase-services.txt')]);
        $adapter = $this->adapter($client);
        $out = $adapter->purchaseSslCertificate('Certificate-Comodo-Essential', 1);
        $this->assertSame(9001, $out['cert_id']);
        $this->assertSame(8001, $out['order_id']);
        $this->assertSame('PurchaseServices', $client->calls[0][2]['body']['command'] ?? null);
        $this->assertSame('Certificate-Comodo-Essential', $client->calls[0][2]['body']['Service'] ?? null);
    }

    public function testPurchaseSslSurfacesEnomError(): void
    {
        $client = new FakeEnomClient([$this->fixture('ssl-purchase-error.txt')]);
        $adapter = $this->adapter($client);
        $this->expectException(Registrar_Exception::class);
        $adapter->purchaseSslCertificate('Certificate-Comodo-Essential');
    }

    public function testPurchaseSslReadsCertIdFromNestedXml(): void
    {
        $client = new FakeEnomClient([$this->fixture('ssl-purchase-services-nested-xml.txt')]);
        $adapter = $this->adapter($client);
        $out = $adapter->purchaseSslCertificate('Certificate-Comodo-Essential', 1);
        $this->assertSame(9010, $out['cert_id']);
        $this->assertSame(8010, $out['order_id']);
    }

    public function testPurchaseSslFallsBackToCertGetCertsWhenCertIdMissing(): void
    {
        $client = new FakeEnomClient([
            $this->fixture('ssl-purchase-order-only.txt'),
            $this->fixture('ssl-cert-get-certs-awaiting.txt'),
        ]);
        $adapter = $this->adapter($client);
        $out = $adapter->purchaseSslCertificate('Certificate-Comodo-Essential', 1);
        $this->assertSame(9011, $out['cert_id']);
        $this->assertSame(8011, $out['order_id']);
        $purchaseCalls = 0;
        foreach ($client->calls as $call) {
            if (($call[2]['body']['command'] ?? '') === 'PurchaseServices') {
                ++$purchaseCalls;
            }
        }
        $this->assertSame(1, $purchaseCalls, 'retry must not call PurchaseServices twice when CertGetCerts resolves the slot');
    }

    public function testFindSslCertificateSlotMatchesOrderId(): void
    {
        $client = new FakeEnomClient([$this->fixture('ssl-cert-get-certs-awaiting.txt')]);
        $adapter = $this->adapter($client);
        $slot = $adapter->findSslCertificateSlot('Certificate-Comodo-Essential', 8011, 'simonbalol.com');
        $this->assertNotNull($slot);
        $this->assertSame(9011, $slot['cert_id']);
        $this->assertArrayNotHasKey('DomainNameContains', $client->calls[0][2]['body'] ?? []);
    }

    public function testFindSslCertificateSlotIgnoresDomainFilterWhenNotConfigured(): void
    {
        $client = new FakeEnomClient([$this->fixture('ssl-cert-get-certs-unconfigured-sandbox.txt')]);
        $adapter = $this->adapter($client);
        $slot = $adapter->findSslCertificateSlot('Certificate-Comodo-Essential', 162948059, 'simonbalol.com');
        $this->assertNotNull($slot);
        $this->assertSame(149823, $slot['cert_id']);
        $this->assertSame(162948059, $slot['order_id']);
    }

    public function testValidateSslCertificateForLinkUsesCertGetCertDetail(): void
    {
        $client = new FakeEnomClient([$this->fixture('ssl-cert-get-cert-detail-unconfigured.txt')]);
        $adapter = $this->adapter($client);
        $row = $adapter->validateSslCertificateForLink('Certificate-Comodo-Essential', 149823);
        $this->assertSame(149823, $row['cert_id']);
        $this->assertSame('CertGetCertDetail', $client->calls[0][2]['body']['command'] ?? null);
    }

    public function testResolveSandboxPurchaseFixture(): void
    {
        $client = new FakeEnomClient([]);
        $adapter = $this->adapter($client);
        $parsed = $adapter->resolveSslPurchaseIds(
            'Certificate-Comodo-Essential',
            ['ErrCount' => '0', 'CertID' => '149823', 'OrderID' => '162948059', 'Done' => 'true']
        );
        $this->assertSame(149823, $parsed['cert_id']);
        $this->assertSame(162948059, $parsed['order_id']);
    }

    public function testTestSslApiCallsCertGetCerts(): void
    {
        $client = new FakeEnomClient([$this->fixture('ssl-cert-get-certs.txt')]);
        $adapter = $this->adapter($client);
        $out = $adapter->testSslApi();
        $this->assertTrue($out['ok']);
        $this->assertSame('CertGetCerts', $client->calls[0][2]['body']['command'] ?? null);
    }

    public function testCertParseCsrAndApproverEmails(): void
    {
        $client = new FakeEnomClient([
            $this->fixture('ssl-cert-parse-csr.txt'),
            $this->fixture('ssl-approver-emails.txt'),
        ]);
        $adapter = $this->adapter($client);
        $parsed = $adapter->certParseCsr("-----BEGIN CERTIFICATE REQUEST-----\nMIIB...\n-----END CERTIFICATE REQUEST-----", 149823);
        $this->assertSame('www.example.com', $parsed['CommonName'] ?? null);
        $this->assertSame('www.example.com', $parsed['DomainName'] ?? null);
        $emails = $adapter->certGetApproverEmails(149823, 'example.com');
        $this->assertSame('CertGetApproverEmail', $client->calls[1][2]['body']['command'] ?? null);
        $this->assertSame('149823', (string) ($client->calls[1][2]['body']['CertID'] ?? ''));
        $this->assertSame('example.com', (string) ($client->calls[1][2]['body']['Domain'] ?? ''));
        $this->assertContains('admin@example.com', $emails);
        $this->assertContains('hostmaster@example.com', $emails);
    }

    public function testSandboxCsrParseAndApproverFixture(): void
    {
        $client = new FakeEnomClient([
            $this->fixture('ssl-cert-parse-csr-sandbox.txt'),
            $this->fixture('ssl-approver-emails-sandbox.txt'),
        ]);
        $adapter = $this->adapter($client);
        $parsed = $adapter->certParseCsr('-----BEGIN CERTIFICATE REQUEST-----\nMIIC\n-----END CERTIFICATE REQUEST-----', 149823);
        $this->assertSame('simonbalol.com', $parsed['DomainName'] ?? null);
        $emails = $adapter->certGetApproverEmails(149823, 'simonbalol.com');
        $this->assertContains('admin@simonbalol.com', $emails);
    }
}