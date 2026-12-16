<?php

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use Carbon\CarbonImmutable;

/**
 * A host driver's payload, stored under keys FakeAuthPayload doesn't read.
 */
final readonly class HostAuthPayload implements AuthPayload
{
	public function __construct( public string $token )
	{
	}

	public static function fromArray( array $data ): static
	{
		return new static( (string) ( $data['token'] ?? '' ) );
	}

	public function version(): int
	{
		return 1;
	}

	public function expiresAt(): ?CarbonImmutable
	{
		return null;
	}

	public function credentialKey(): string
	{
		return 'host:' . $this->token;
	}

	public function toArray(): array
	{
		return [ 'v' => 1, 'token' => $this->token ];
	}
}
