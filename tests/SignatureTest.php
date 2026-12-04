<?php

namespace Aisenger\HubConnector\Tests;

use PHPUnit\Framework\TestCase;
use Aisenger\HubConnector\Signature;

class SignatureTest extends TestCase
{
    /** Computed by the Hub (packages/server connector-signature.ts): both sides must agree. */
    public function test_it_signs_exactly_like_the_hub(): void
    {
        $this->assertSame(
            'v1=ed59d81d89d0fec67c56158b7dfa3975c309fd2c22ea9b17dafad83f0472bc0a',
            Signature::sign('hs_test_secret', 'POST', '/connectors/v1/events?x=1', '{"events":[]}', 1793700000),
        );
        $this->assertSame(
            'v1=72857bcdfc49752f53ddb327797db87100dc19c04802ac638ef346348a90c587',
            Signature::sign('hs_test_secret', 'get', '/hub/v1/ping', '', 1793700000),
        );
    }

    public function test_it_checks_freshness_and_the_signature(): void
    {
        $sig = Signature::sign('s', 'GET', '/hub/v1/ping', '', 1000);
        $this->assertNull(Signature::check('s', 'GET', '/hub/v1/ping', '', '1000', $sig, 300, 1100));
        $this->assertSame('stale', Signature::check('s', 'GET', '/hub/v1/ping', '', '1000', $sig, 300, 1400));
        $this->assertSame('mismatch', Signature::check('other', 'GET', '/hub/v1/ping', '', '1000', $sig, 300, 1100));
        $this->assertSame('mismatch', Signature::check('s', 'GET', '/hub/v1/products', '', '1000', $sig, 300, 1100));
        $this->assertSame('missing', Signature::check('s', 'GET', '/hub/v1/ping', '', null, $sig, 300, 1100));
        $this->assertSame('missing', Signature::check('s', 'GET', '/hub/v1/ping', '', '1000', null, 300, 1100));
    }
}
