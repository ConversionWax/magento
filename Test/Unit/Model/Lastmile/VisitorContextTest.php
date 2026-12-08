<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Test\Unit\Model\Lastmile;

use ConversionWax\Connector\Model\Lastmile\HeaderIdentity;
use ConversionWax\Connector\Model\Lastmile\VisitorContext;
use Laminas\Http\Header\GenericHeader;
use Laminas\Http\Headers;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\Http as ResponseHttp;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class VisitorContextTest extends TestCase
{
    private const VISITOR_ID = '11111111-2222-4333-8444-555555555555';
    private const LM_SESSION_ID = '66666666-7777-4888-8999-aaaaaaaaaaaa';

    /** @var array<string, string> */
    private array $jar = ['_cwid' => self::VISITOR_ID];

    /** @var string[] names of every Set-Cookie written, in order */
    private array $setCookies = [];

    /** @var array<string, PublicCookieMetadata> the metadata of the last write of each cookie */
    private array $metadata = [];

    /** @var string[] */
    private array $noCacheCalls = [];

    /**
     * A fresh VisitorContext per call simulates a fresh request reading the shared cookie jar.
     *
     * @param string|null $cacheControl the response's Cache-Control, or null for no header yet
     * @param array<string, string> $server
     * @param array<string, string> $requestHeaders request headers (X-Cwax-Visitor-Id, X-Cwax-Session-Id)
     */
    private function context(
        ?string $cacheControl = null,
        string $method = 'POST',
        string $uri = 'https://shop.test/checkout/cart/add/',
        array $server = [],
        array $requestHeaders = []
    ): VisitorContext {
        $manager = $this->createStub(CookieManagerInterface::class);
        $manager->method('getCookie')->willReturnCallback(fn (string $n) => $this->jar[$n] ?? null);
        $manager->method('setPublicCookie')->willReturnCallback(
            function (string $name, string $value, PublicCookieMetadata $metadata): void {
                $this->jar[$name] = $value;
                $this->setCookies[] = $name;
                $this->metadata[$name] = $metadata;
            }
        );
        $factory = $this->createStub(CookieMetadataFactory::class);
        $factory->method('createPublicCookieMetadata')->willReturnCallback(
            static fn (): PublicCookieMetadata => new PublicCookieMetadata()
        );
        $request = $this->createStub(Http::class);
        $request->method('getMethod')->willReturn($method);
        $request->method('getUriString')->willReturn($uri);
        $request->method('getServer')->willReturnCallback(
            static fn (string $key): ?string => $server[$key] ?? null
        );
        $request->method('getHeader')->willReturnCallback(
            static fn (string $name): string|false => $requestHeaders[$name] ?? false
        );
        $headerIdentity = new HeaderIdentity($request);
        $headers = new Headers();
        if ($cacheControl !== null) {
            $headers->addHeader(new GenericHeader('Cache-Control', $cacheControl));
        }
        $response = $this->createStub(ResponseHttp::class);
        $response->method('getHeaders')->willReturn($headers);
        $response->method('setNoCacheHeaders')->willReturnCallback(
            function () use ($headers, $response): ResponseHttp {
                $this->noCacheCalls[] = 'setNoCacheHeaders';
                $headers->clearHeaders();
                $headers->addHeader(
                    new GenericHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store')
                );
                return $response;
            }
        );

        return new VisitorContext(
            $manager,
            $factory,
            $request,
            $response,
            $this->createStub(LoggerInterface::class),
            $headerIdentity
        );
    }

    /** @param array<string, mixed> $session */
    private function lmSession(array $session = []): string
    {
        $now = (int) round(microtime(true) * 1000);

        return rawurlencode(json_encode($session + [
            'sid' => self::LM_SESSION_ID,
            'st' => $now - 60000,
            'la' => $now - 1000,
            'pv' => 3,
            'src' => 'google',
            'med' => 'organic',
        ]));
    }

    /** @return array<string, mixed> */
    private function writtenSession(): array
    {
        return json_decode(rawurldecode($this->jar['_cws']), true);
    }

    public function testAnLmJsSessionIsAdoptedAndNeverWritten(): void
    {
        $this->jar['_cws'] = $this->lmSession(['geo' => 'US,CA']);
        $context = $this->context();

        $identity = $context->get();
        $context->flush();

        $this->assertSame(self::VISITOR_ID, $identity['visitorId']);
        $this->assertSame(self::LM_SESSION_ID, $identity['sessionId']);
        $this->assertFalse($identity['isNew'], 'lm.js already started this session');
        $this->assertSame('US,CA', $identity['geo']);
        $this->assertSame(['_cwid'], $this->setCookies);
    }

    public function testAnLmJsSessionIsAdoptedEvenWhenIdle(): void
    {
        // lm.js rolls its own session over on the next page; Magento never fights it for the cookie.
        $this->jar['_cws'] = $this->lmSession(['la' => 1]);
        $context = $this->context();

        $this->assertSame(self::LM_SESSION_ID, $context->get()['sessionId']);
        $context->flush();
        $this->assertNotContains('_cws', $this->setCookies);
    }

    public function testTheExistingVisitorIdIsSentAgainForFourHundredDays(): void
    {
        $this->jar['_cws'] = $this->lmSession();
        $context = $this->context();
        $context->get();
        $context->flush();

        $this->assertSame(self::VISITOR_ID, $this->jar['_cwid']);
        $metadata = $this->metadata['_cwid'];
        $this->assertSame(34560000, $metadata->getDuration());
        $this->assertSame('/', $metadata->getPath());
        $this->assertTrue($metadata->getSecure());
        $this->assertFalse($metadata->getHttpOnly());
        $this->assertSame('Lax', $metadata->getSameSite());
    }

    public function testACommerceRequestWithoutIdentityMintsVisitorAndSession(): void
    {
        $this->jar = [];
        $context = $this->context();

        $identity = $context->get();
        $context->flush();

        $this->assertIsArray($identity);
        $this->assertTrue($identity['isNew']);
        $this->assertSame($identity['visitorId'], $this->jar['_cwid']);
        $session = $this->writtenSession();
        $this->assertSame($identity['sessionId'], $session['sid']);
        $this->assertSame($session['st'], $session['la'], 'st === la marks a freshly minted session');
        $this->assertSame(1, $session['mg']);
        $this->assertSame(['_cwid', '_cws'], $this->setCookies);
        $this->assertNull($this->metadata['_cws']->getDuration(), '_cws is a session cookie');
        $this->assertSame('/', $this->metadata['_cws']->getPath());
        $this->assertTrue($this->metadata['_cws']->getSecure());
    }

    public function testAKnownVisitorWithoutASessionGetsOneOfMagentosOwn(): void
    {
        $context = $this->context();

        $identity = $context->get();
        $context->flush();

        $this->assertSame(self::VISITOR_ID, $identity['visitorId']);
        $this->assertTrue($identity['isNew']);
        $this->assertSame($identity['sessionId'], $this->writtenSession()['sid']);
    }

    public function testAMagentoSessionIsKeptAliveAcrossRequests(): void
    {
        $first = $this->context();
        $sessionId = $first->get()['sessionId'];
        $first->flush();
        $minted = $this->writtenSession();

        $second = $this->context();
        $identity = $second->get();
        $second->flush();

        $this->assertSame($sessionId, $identity['sessionId']);
        $this->assertFalse($identity['isNew']);
        $this->assertSame($minted['st'], $identity['startedAt']);
        $this->assertGreaterThanOrEqual($minted['la'], $this->writtenSession()['la']);
        $this->assertSame(1, $this->writtenSession()['mg']);
    }

    public function testKeepingAMagentoSessionAliveKeepsEveryKeyLmJsAdded(): void
    {
        $this->jar['_cws'] = $this->lmSession(['mg' => 1, 'po' => ['100'], 'geo' => 'DE']);
        $context = $this->context();
        $context->get();
        $context->flush();

        $session = $this->writtenSession();
        $this->assertSame(['100'], $session['po']);
        $this->assertSame('DE', $session['geo']);
        $this->assertSame(3, $session['pv']);
    }

    public function testAnIdleMagentoSessionIsReplaced(): void
    {
        $this->jar['_cws'] = $this->lmSession(['mg' => 1, 'la' => (int) round(microtime(true) * 1000) - 1800001]);
        $context = $this->context();

        $identity = $context->get();

        $this->assertTrue($identity['isNew']);
        $this->assertNotSame(self::LM_SESSION_ID, $identity['sessionId']);
    }

    /** @return array<string, array{string}> */
    public static function cacheableHeaders(): array
    {
        return [
            'public with max-age' => ['public, max-age=86400, s-maxage=86400'],
            'public with a short max-age' => ['public, max-age=60'],
        ];
    }

    #[DataProvider('cacheableHeaders')]
    public function testACacheableGetNeverMintsOrWritesCookies(string $cacheControl): void
    {
        $this->jar = [];
        $context = $this->context($cacheControl, 'GET', 'https://shop.test/blue-shirt.html');

        $this->assertNull($context->get());
        $context->flush();
        $this->assertSame([], $this->setCookies);
    }

    public function testACacheableGetNeverRefreshesAKnownVisitor(): void
    {
        $this->jar['_cws'] = $this->lmSession();
        $context = $this->context('public, max-age=86400', 'GET');

        $this->assertIsArray($context->get(), 'events may still use the identity');
        $context->flush();
        $this->assertSame([], $this->setCookies);
    }

    public function testAGetWithUnknownCacheabilityNeverMints(): void
    {
        $this->jar = [];

        $this->assertNull($this->context(null, 'GET')->get());
    }

    public function testAnUnknownRequestMethodIsJudgedByItsHeaderOnly(): void
    {
        $this->jar = [];

        $this->assertNull($this->context(null, '')->get());
    }

    public function testDeclaringAGetUncacheableAllowsAMintThatPersists(): void
    {
        $this->jar = [];
        $context = $this->context(null, 'GET', 'https://shop.test/checkout/');

        $context->declareUncacheable();
        $identity = $context->get();
        $context->flush();

        $this->assertSame(['setNoCacheHeaders'], $this->noCacheCalls);
        $this->assertTrue($identity['isNew']);
        $this->assertSame(['_cwid', '_cws'], $this->setCookies);
    }

    public function testAPostLaterMarkedPublicIsMintedButNeverWritten(): void
    {
        $this->jar = [];
        $context = $this->context('public, max-age=600');

        $this->assertIsArray($context->get());
        $context->flush();
        $this->assertSame([], $this->setCookies);
    }

    public function testARepeatedFlushWithUnchangedStateWritesNoSecondSetCookie(): void
    {
        $this->jar = [];
        $context = $this->context();
        $context->get();

        $context->flush();
        $context->flush();

        $this->assertSame(['_cwid', '_cws'], $this->setCookies);
    }

    public function testNothingIsWrittenWhenNoEventResolvedIdentity(): void
    {
        $this->context()->flush();

        $this->assertSame([], $this->setCookies);
    }

    public function testSessionNumberAndPurchaseComeFromTheSummaryClaims(): void
    {
        $this->jar['_cws'] = $this->lmSession();
        $claims = rtrim(strtr(base64_encode(json_encode(['v' => 1, 'sc' => 4, 'hp' => 1])), '+/', '-_'), '=');
        $this->jar['_cwvs'] = $claims . '.signature';

        $identity = $this->context()->get();

        $this->assertSame(4, $identity['number']);
        $this->assertTrue($identity['hadPurchase']);
    }

    public function testWithoutClaimsTheSessionIsTheFirstWithNoPurchase(): void
    {
        $identity = $this->context()->get();

        $this->assertSame(1, $identity['number']);
        $this->assertFalse($identity['hadPurchase']);
    }

    /** @return array<string, array{string}> */
    public static function brokenSessions(): array
    {
        return [
            'not JSON' => ['abc'],
            'no sid' => [rawurlencode('{"st":1}')],
            'sid not a UUID' => [rawurlencode('{"sid":"x","la":1}')],
        ];
    }

    #[DataProvider('brokenSessions')]
    public function testABrokenSessionCookieIsReplacedByAMint(string $raw): void
    {
        $this->jar['_cws'] = $raw;

        $identity = $this->context()->get();

        $this->assertTrue($identity['isNew']);
    }

    public function testAMintTakesTheEntryFromTheSameHostReferer(): void
    {
        $this->jar = [];

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/sale?utm_source=google&gclid=abc&token=secret',
        ])->get();

        $this->assertSame('/sale?utm_source=google&gclid=abc', $context['entryUrl']);
        $this->assertNull($context['entryReferrer']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function adParamNames(): array
    {
        $names = [
            'gclid', 'gbraid', 'wbraid', 'dclid', 'fbclid', 'ttclid', 'msclkid', 'epik', 'sccid', 'li_fat_id',
            'twclid', 'rdt_cid',
            'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
            'gad_source', 'gad_campaignid', 'pp',
        ];

        return array_combine($names, array_map(static fn (string $n): array => [$n], $names));
    }

    #[DataProvider('adParamNames')]
    public function testEveryAdParameterIsKeptOnTheEntryUrl(string $name): void
    {
        $this->jar = [];

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/sale?' . $name . '=v1&token=secret',
        ])->get();

        $this->assertSame('/sale?' . $name . '=v1', $context['entryUrl']);
    }

    public function testOtherParametersAreStillDroppedFromTheEntryUrl(): void
    {
        $this->jar = [];

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/sale?gad_source=1&key=abc&ppx=1&rdt_cid=r1',
        ])->get();

        $this->assertSame('/sale?gad_source=1&rdt_cid=r1', $context['entryUrl']);
    }

    public function testALongValueIsDroppedNotCutAndTheClickIdStaysWhole(): void
    {
        $this->jar = [];
        $gclid = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/p?utm_term=' . str_repeat('a', 2010) . '&gclid=' . $gclid,
        ])->get();

        $this->assertSame('/p?gclid=' . $gclid, $context['entryUrl']);
    }

    public function testAValueOfExactlyTheLimitIsKeptAndOneOverIsDropped(): void
    {
        $this->jar = [];
        $kept = str_repeat('b', 200);

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/p?utm_term=' . $kept . '&utm_content=' . str_repeat('c', 201) . '&gclid=g1',
        ])->get();

        $this->assertSame('/p?utm_term=' . $kept . '&gclid=g1', $context['entryUrl']);
    }

    public function testAtMostTwentyParametersAreKept(): void
    {
        $this->jar = [];
        $query = [];
        for ($i = 1; $i <= 25; $i++) {
            $query[] = 'utm_p' . $i . '=v';
        }

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/p?' . implode('&', $query),
        ])->get();

        $this->assertSame(20, substr_count($context['entryUrl'], '='));
        $this->assertStringContainsString('utm_p20=v', $context['entryUrl']);
        $this->assertStringNotContainsString('utm_p21=v', $context['entryUrl']);
    }

    public function testOverTheTotalLimitWholeParametersAreDroppedFromTheEnd(): void
    {
        $this->jar = [];
        $values = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'utm_a', 'utm_b', 'utm_c', 'utm_d', 'utm_e'] as $name) {
            $values[$name] = str_repeat('x', 200);
        }

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/p?' . http_build_query($values) . '&gclid=late',
        ])->get();

        $url = $context['entryUrl'];
        $this->assertLessThanOrEqual(2048, strlen($url));
        $this->assertStringContainsString('utm_source=' . str_repeat('x', 200), $url);
        $this->assertStringContainsString('gclid=late', $url);
        foreach (explode('&', substr($url, strlen('/p?'))) as $pair) {
            [$name, $value] = explode('=', $pair, 2);
            $this->assertSame($name === 'gclid' ? 4 : 200, strlen($value), 'no value is cut');
        }
    }

    public function testALongCampaignNameIsKeptForTheClassifier(): void
    {
        $this->jar = [];
        $campaign = str_repeat('c', 250);

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/p?utm_source=google&utm_campaign=' . $campaign . '&gclid=g1',
        ])->get();

        $this->assertSame('/p?utm_source=google&utm_campaign=' . $campaign . '&gclid=g1', $context['entryUrl']);
    }

    public function testAClickIdIsKeptFirstWhenLongParametersComeBeforeIt(): void
    {
        $this->jar = [];
        $values = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'utm_a', 'utm_b', 'utm_c', 'utm_d', 'utm_e'] as $name) {
            $values[$name] = str_repeat('x', 200);
        }

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/p?' . http_build_query($values) . '&gclid=late',
        ])->get();

        $url = $context['entryUrl'];
        $this->assertLessThanOrEqual(2048, strlen($url));
        $this->assertStringEndsWith('&gclid=late', $url);
        $this->assertStringContainsString('utm_campaign=' . str_repeat('x', 200), $url);
        $this->assertStringNotContainsString('utm_e=', $url);
    }

    public function testARefererOverTheReadLimitLosesOnlyItsLastPartialParameter(): void
    {
        $this->jar = [];
        $referer = 'https://shop.test/p?gclid=g1&key=' . str_repeat('k', 8100) . '&fbclid=' . str_repeat('f', 150);

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => $referer,
        ])->get();

        $this->assertSame('/p?gclid=g1', $context['entryUrl']);
    }

    public function testTheEntryKeepsEveryAdClickId(): void
    {
        $this->jar = [];

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://shop.test/sale?rdt_cid=r1&dclid=d1&ScCid=s1&ttclid=t1&token=secret',
        ])->get();

        $this->assertSame('/sale?rdt_cid=r1&dclid=d1&ScCid=s1&ttclid=t1', $context['entryUrl']);
    }

    public function testTheRefererHostIsComparedWithoutThePort(): void
    {
        $this->jar = [];

        $context = $this->context(server: [
            'HTTP_HOST' => 'shop.test:8443',
            'HTTP_REFERER' => 'https://shop.test:8443/sale',
        ])->get();

        $this->assertSame('/sale', $context['entryUrl']);
    }

    public function testAnExternalRefererIsTheReferrerWithoutQueryOrFragment(): void
    {
        $this->jar = [];

        $context = $this->context(uri: 'https://shop.test/sale', server: [
            'HTTP_HOST' => 'shop.test',
            'HTTP_REFERER' => 'https://news.test/story?email=a@b.test#top',
        ])->get();

        $this->assertSame('/sale', $context['entryUrl']);
        $this->assertSame('https://news.test/story', $context['entryReferrer']);
    }

    public function testAGuestCartIdNeverReachesTheEntryUrl(): void
    {
        $this->jar = [];

        $context = $this->context(uri: 'https://shop.test/rest/default/V1/guest-carts/s3cr3tMask/payment-information')
            ->get();

        $this->assertSame('/rest/default/V1/guest-carts/-/payment-information', $context['entryUrl']);
    }

    // CWTASKS-101: headless stores send lm.js's ids as headers, and the quote keeps them for later requests.

    private const HEADER_VISITOR_ID = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    private const HEADER_SESSION_ID = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';
    private const STORED_VISITOR_ID = 'cccccccc-dddd-4eee-8fff-000000000000';
    private const STORED_SESSION_ID = 'dddddddd-eeee-4fff-8000-111111111111';

    /** @return array<string, string> */
    private function idHeaders(): array
    {
        return [
            HeaderIdentity::VISITOR_HEADER => self::HEADER_VISITOR_ID,
            HeaderIdentity::SESSION_HEADER => self::HEADER_SESSION_ID,
        ];
    }

    public function testHeaderIdsWinAndAreNeverWrittenAsCookies(): void
    {
        $this->jar = [];
        $context = $this->context(requestHeaders: $this->idHeaders());

        $identity = $context->get();
        $context->flush();

        $this->assertSame(self::HEADER_VISITOR_ID, $identity['visitorId']);
        $this->assertSame(self::HEADER_SESSION_ID, $identity['sessionId']);
        $this->assertFalse($identity['isNew'], 'lm.js started this session on the front end');
        $this->assertSame([], $this->setCookies, 'the ids belong to the front end host');
    }

    public function testHeaderIdsWinOverCookiesOnTheMagentoHost(): void
    {
        $this->jar['_cws'] = $this->lmSession();
        $identity = $this->context(requestHeaders: $this->idHeaders())->get();

        $this->assertSame(self::HEADER_VISITOR_ID, $identity['visitorId']);
        $this->assertSame(self::HEADER_SESSION_ID, $identity['sessionId']);
    }

    /** @return array<string, array{0: string}> */
    public static function badHeaderValues(): array
    {
        return [
            'not a uuid' => ['visitor-1'],
            'uuid with junk' => [self::HEADER_VISITOR_ID . 'x'],
            'empty' => [''],
            'two values' => [self::HEADER_VISITOR_ID . ', ' . self::HEADER_SESSION_ID],
        ];
    }

    #[DataProvider('badHeaderValues')]
    public function testABadHeaderIsIgnoredAndTheCookieIsUsed(string $value): void
    {
        $this->jar['_cws'] = $this->lmSession();
        $identity = $this->context(requestHeaders: [
            HeaderIdentity::VISITOR_HEADER => $value,
            HeaderIdentity::SESSION_HEADER => $value,
        ])->get();

        $this->assertSame(self::VISITOR_ID, $identity['visitorId']);
        $this->assertSame(self::LM_SESSION_ID, $identity['sessionId']);
    }

    public function testStoredQuoteIdsAreUsedWhenNoHeaderOrCookieExists(): void
    {
        $this->jar = [];
        $context = $this->context();
        $context->useStored(self::STORED_VISITOR_ID, self::STORED_SESSION_ID);

        $identity = $context->get();
        $context->flush();

        $this->assertSame(self::STORED_VISITOR_ID, $identity['visitorId']);
        $this->assertSame(self::STORED_SESSION_ID, $identity['sessionId']);
        $this->assertFalse($identity['isNew']);
        $this->assertSame([], $this->setCookies);
    }

    public function testStoredIdsAreUsedEvenOnARequestThatCouldNotMint(): void
    {
        // A cacheable GET could never mint, but ids stored on the quote need no cookie to persist.
        $this->jar = [];
        $context = $this->context('public, max-age=600', 'GET');
        $this->assertNull($context->get());

        $context->useStored(self::STORED_VISITOR_ID, self::STORED_SESSION_ID);
        $this->assertSame(self::STORED_VISITOR_ID, $context->get()['visitorId']);
    }

    public function testTheCookieWinsOverStoredIds(): void
    {
        $this->jar['_cws'] = $this->lmSession();
        $context = $this->context();
        $context->useStored(self::STORED_VISITOR_ID, self::STORED_SESSION_ID);

        $identity = $context->get();

        $this->assertSame(self::VISITOR_ID, $identity['visitorId']);
        $this->assertSame(self::LM_SESSION_ID, $identity['sessionId']);
    }

    public function testAStoredSessionOfAnotherVisitorIsNotAdopted(): void
    {
        // The header visitor differs from the cart's stored visitor: its session is not this visitor's.
        $this->jar = [];
        $context = $this->context(requestHeaders: [HeaderIdentity::VISITOR_HEADER => self::HEADER_VISITOR_ID]);
        $context->useStored(self::STORED_VISITOR_ID, self::STORED_SESSION_ID);

        $identity = $context->get();

        $this->assertSame(self::HEADER_VISITOR_ID, $identity['visitorId']);
        $this->assertNotSame(self::STORED_SESSION_ID, $identity['sessionId']);
        $this->assertTrue($identity['isNew'], 'a POST may mint the missing session');
    }

    public function testStoredIdsAreIgnoredAfterIdentityWasResolved(): void
    {
        $this->jar['_cws'] = $this->lmSession();
        $context = $this->context();
        $context->get();
        $context->useStored(self::STORED_VISITOR_ID, self::STORED_SESSION_ID);

        $this->assertSame(self::VISITOR_ID, $context->get()['visitorId']);
    }

    public function testInvalidStoredIdsAreIgnored(): void
    {
        $this->jar = [];
        $context = $this->context('public, max-age=600', 'GET');
        $context->useStored('not-a-uuid', self::STORED_SESSION_ID);

        $this->assertNull($context->get());
    }

    public function testStoredIdsCountAsConsentOnlyWhenAskedAndComplete(): void
    {
        $context = $this->context();
        $this->assertFalse($context->hasStoredConsent());
        $context->useStored(self::STORED_VISITOR_ID, self::STORED_SESSION_ID);
        $this->assertFalse($context->hasStoredConsent(), 'add to cart, checkout and identify need the live signal');
        $context->useStored(self::STORED_VISITOR_ID, null, true);
        $this->assertFalse($context->hasStoredConsent(), 'a visitor without a session is not enough');
        $context->useStored(self::STORED_VISITOR_ID, self::STORED_SESSION_ID, true);
        $this->assertTrue($context->hasStoredConsent());
    }

    public function testCurrentNeverResolves(): void
    {
        $this->jar = [];
        $context = $this->context();

        $this->assertNull($context->current());
        $identity = $context->get();
        $this->assertSame($identity, $context->current());
    }
}
