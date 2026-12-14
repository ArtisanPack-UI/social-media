<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Support\GraphemeCounter;

it( 'uses a strategy that counts adjacent pictographs separately', function (): void {
	expect( GraphemeCounter::strategy() )->toBeIn( [ 'pcre', 'corrected', 'intl' ] )
		->and( GraphemeCounter::count( "\u{1F44D}\u{1F44D}" ) )->toBe( 2 );
} );

it( 'counts adjacent emoji sequences separately with the corrected pattern', function ( string $text, int $expected ): void {
	expect( GraphemeCounter::countWith( GraphemeCounter::CORRECTED_PATTERN, $text ) )->toBe( $expected );
} )->with( [
	'two thumbs'           => [ "\u{1F44D}\u{1F44D}", 2 ],
	'two families'         => [ str_repeat( "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}", 2 ), 2 ],
	'121 families'         => [ str_repeat( "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}", 121 ), 121 ],
	'skin tones'           => [ "\u{1F44D}\u{1F3FD}\u{1F44D}\u{1F3FF}", 2 ],
	'variation selector'   => [ "\u{2764}\u{FE0F}\u{2764}\u{FE0F}", 2 ],
	'flags'                => [ "\u{1F1FA}\u{1F1F8}\u{1F1EF}\u{1F1F5}", 2 ],
	'keycap'               => [ "#\u{FE0F}\u{20E3}1", 2 ],
	'text around emoji'    => [ "a\u{1F44D}b", 3 ],
	'trailing joiner'      => [ "\u{1F44D}\u{200D}a", 2 ],
	'combining mark'       => [ "cafe\u{0301}", 4 ],
	'hangul syllable'      => [ "\u{1100}\u{1161}\u{11A8}", 1 ],
	'crlf'                 => [ "a\r\nb", 3 ],
] );

it( 'agrees with \X on every shipped vector', function (): void {
	$vectors = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/resources/test-vectors/text-measure.json' ), true, flags: JSON_THROW_ON_ERROR );

	foreach ( $vectors['cases'] as $case ) {
		expect( GraphemeCounter::countWith( GraphemeCounter::CORRECTED_PATTERN, $case['input'] ) )
			->toBe( GraphemeCounter::countWith( GraphemeCounter::PATTERN, $case['input'] ), $case['id'] );
	}
} )->skip( fn (): bool => 'pcre' !== GraphemeCounter::strategy(), 'This PCRE2 has the \X pictograph bug.' );

it( 'throws instead of reporting zero when PCRE fails', function (): void {
	GraphemeCounter::countWith( '/(?:a+)+$/u', str_repeat( 'a', 5000 ) . 'b' );
} )->throws( RuntimeException::class, 'could not be measured' );
