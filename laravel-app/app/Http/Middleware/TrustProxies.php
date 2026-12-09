<?php

namespace App\Http\Middleware;

use Fideloper\Proxy\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * Nginx on Ogera's own host is the edge. Only the local proxy may
     * supply forwarded headers; client-supplied values are ignored.
     *
     * @var array|string
     */
    protected $proxies = '127.0.0.1';

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers = Request::HEADER_X_FORWARDED_ALL;
}
