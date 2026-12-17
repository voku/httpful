<?php

declare(strict_types=1);

namespace Httpful\tests;

use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * A PSR-7 request that is not a {@see \Httpful\Request}.
 *
 * Lets tests send a foreign request through the code paths that convert it
 * into an httpful request first.
 *
 * @internal
 */
final class ForeignPsrRequest implements RequestInterface
{
    /**
     * @var RequestInterface
     */
    private $inner;

    public function __construct(RequestInterface $inner)
    {
        $this->inner = $inner;
    }

    public function getProtocolVersion(): string
    {
        return $this->inner->getProtocolVersion();
    }

    public function withProtocolVersion($version): MessageInterface
    {
        return new self($this->inner->withProtocolVersion($version));
    }

    public function getHeaders(): array
    {
        return $this->inner->getHeaders();
    }

    public function hasHeader($name): bool
    {
        return $this->inner->hasHeader($name);
    }

    public function getHeader($name): array
    {
        return $this->inner->getHeader($name);
    }

    public function getHeaderLine($name): string
    {
        return $this->inner->getHeaderLine($name);
    }

    public function withHeader($name, $value): MessageInterface
    {
        return new self($this->inner->withHeader($name, $value));
    }

    public function withAddedHeader($name, $value): MessageInterface
    {
        return new self($this->inner->withAddedHeader($name, $value));
    }

    public function withoutHeader($name): MessageInterface
    {
        return new self($this->inner->withoutHeader($name));
    }

    public function getBody(): StreamInterface
    {
        return $this->inner->getBody();
    }

    public function withBody(StreamInterface $body): MessageInterface
    {
        return new self($this->inner->withBody($body));
    }

    public function getRequestTarget(): string
    {
        return $this->inner->getRequestTarget();
    }

    public function withRequestTarget($requestTarget): RequestInterface
    {
        return new self($this->inner->withRequestTarget($requestTarget));
    }

    public function getMethod(): string
    {
        return $this->inner->getMethod();
    }

    public function withMethod($method): RequestInterface
    {
        return new self($this->inner->withMethod($method));
    }

    public function getUri(): UriInterface
    {
        return $this->inner->getUri();
    }

    public function withUri(UriInterface $uri, $preserveHost = false): RequestInterface
    {
        return new self($this->inner->withUri($uri, $preserveHost));
    }
}
