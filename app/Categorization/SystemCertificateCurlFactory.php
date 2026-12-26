<?php

declare(strict_types=1);

namespace App\Categorization;

use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\EasyHandle;
use Psr\Http\Message\RequestInterface;

final readonly class SystemCertificateCurlFactory implements CurlFactoryInterface
{
    private const MAX_HANDLES = 1;

    private CurlFactory $factory;

    public function __construct()
    {
        $this->factory = new CurlFactory(self::MAX_HANDLES);
    }

    public function create(RequestInterface $request, array $options): EasyHandle
    {
        $easy = $this->factory->create($request, $options);
        curl_setopt($easy->handle, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);

        return $easy;
    }

    public function release(EasyHandle $easy): void
    {
        $this->factory->release($easy);
    }
}
