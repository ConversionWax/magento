<?php

declare(strict_types=1);

namespace ConversionWax\Connector\Model\Lastmile;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;

/**
 * Visitor and session ids that a headless front end sends on its GraphQL and REST calls (CWTASKS-101).
 *
 * On a headless store lm.js runs on the front end host, so its `_cwid` and `_cws` cookies never reach the
 * Magento API host. The front end reads them (`lastMileHeaders()` in `@conversionwax/lastmile`) and sends
 * the two ids as request headers. A value that is not a UUID is ignored, exactly like a bad cookie.
 */
class HeaderIdentity
{
    public const VISITOR_HEADER = 'X-Cwax-Visitor-Id';
    public const SESSION_HEADER = 'X-Cwax-Session-Id';
    // The same check VisitorContext applies to `_cwid` and `_cws.sid`.
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private readonly RequestInterface $request
    ) {
    }

    public function visitorId(): ?string
    {
        return $this->read(self::VISITOR_HEADER);
    }

    public function sessionId(): ?string
    {
        return $this->read(self::SESSION_HEADER);
    }

    private function read(string $name): ?string
    {
        if (!$this->request instanceof HttpRequest) {
            return null;
        }
        $value = $this->request->getHeader($name);
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return preg_match(self::UUID_PATTERN, $value) === 1 ? $value : null;
    }
}
