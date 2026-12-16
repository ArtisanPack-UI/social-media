<?php

declare( strict_types=1 );

/**
 * Checks the JSON translation catalogues in `lang/`.
 *
 * `lang/en.json` must hold exactly the keys `src/` passes to `__()`,
 * `trans_choice()`, `Translations::line()` and `Translations::choice()`. Run `I18N_EXTRACT=1 ./vendor/bin/pest tests/Feature/TranslationsTest.php`
 * to rewrite it after adding or changing a string, then add the new keys to
 * every other locale.
 */

const SOCIAL_MEDIA_TRANSLATED_LOCALES = [ 'es', 'fr', 'de', 'pt_BR', 'ja', 'zh_CN', 'it', 'ar' ];

/**
 * A catalogue from `lang/`.
 *
 * @return array<string, string>
 */
function socialMediaCatalogue( string $locale ): array
{
	return json_decode( (string) file_get_contents( __DIR__ . '/../../lang/' . $locale . '.json' ), true, flags: JSON_THROW_ON_ERROR );
}

/**
 * Every literal key `src/` passes to `__()`, `trans_choice()`, `Translations::line()` or `Translations::choice()`, sorted.
 *
 * @return array<int, string>
 */
function socialMediaSourceKeys(): array
{
	$keys  = [];
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( __DIR__ . '/../../src', FilesystemIterator::SKIP_DOTS ) );

	foreach ( $files as $file ) {
		if ( 'php' !== $file->getExtension() ) {
			continue;
		}

		$tokens = array_values( array_filter(
			token_get_all( (string) file_get_contents( $file->getPathname() ) ),
			static fn ( array|string $token ): bool => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ),
		) );

		foreach ( $tokens as $index => $token ) {
			if ( ! is_array( $token ) || T_STRING !== $token[0] ) {
				continue;
			}

			$isHelper      = in_array( $token[1], [ '__', 'trans_choice' ], true ) && ! in_array( $tokens[ $index - 1 ][0] ?? null, [ T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ], true );
			$isTranslation = in_array( $token[1], [ 'line', 'choice' ], true )
				&& T_DOUBLE_COLON === ( $tokens[ $index - 1 ][0] ?? null )
				&& 'Translations' === ( $tokens[ $index - 2 ][1] ?? null );

			if ( ! $isHelper && ! $isTranslation ) {
				continue;
			}

			$open = $tokens[ $index + 1 ] ?? null;
			$key  = $tokens[ $index + 2 ] ?? null;

			if ( '(' !== $open ) {
				continue;
			}

			if ( ! is_array( $key ) || T_CONSTANT_ENCAPSED_STRING !== $key[0] || "'" !== $key[1][0] ) {
				throw new RuntimeException( sprintf( '%s:%d passes a key that is not a single-quoted literal.', $file->getPathname(), $token[2] ) );
			}

			$keys[] = strtr( substr( $key[1], 1, -1 ), [ '\\\\' => '\\', "\\'" => "'" ] );
		}
	}

	$keys = array_values( array_unique( $keys ) );
	sort( $keys, SORT_STRING );

	return $keys;
}

/**
 * The number of plural segments a translation of `$key` has in `$locale`.
 *
 * Laravel always picks the first segment for Japanese and Chinese, so those
 * locales use one segment that carries `:count`. Arabic has six forms (zero,
 * one, two, few, many, other).
 */
function socialMediaPluralSegments( string $locale, string $key ): int
{
	if ( ! str_contains( $key, '|' ) ) {
		return 1;
	}

	return match ( $locale ) {
		'ja', 'zh_CN' => 1,
		'ar'          => 6,
		default       => count( explode( '|', $key ) ),
	};
}

/**
 * The `:placeholder` tokens in a string, sorted.
 *
 * @return array<int, string>
 */
function socialMediaPlaceholders( string $text ): array
{
	preg_match_all( '/:[a-z_]+/', $text, $matches );

	$tokens = array_values( array_unique( $matches[0] ) );
	sort( $tokens );

	return $tokens;
}

it( 'lists every source string in the English catalogue', function (): void {
	$keys = socialMediaSourceKeys();

	if ( '1' === getenv( 'I18N_EXTRACT' ) ) {
		file_put_contents(
			__DIR__ . '/../../lang/en.json',
			json_encode( array_combine( $keys, $keys ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n",
		);
	}

	$english = array_keys( socialMediaCatalogue( 'en' ) );

	expect( array_values( array_diff( $keys, $english ) ) )->toBe( [], 'Missing from lang/en.json; run with I18N_EXTRACT=1.' )
		->and( array_values( array_diff( $english, $keys ) ) )->toBe( [], 'No longer used in src/; run with I18N_EXTRACT=1.' )
		->and( $english )->toBe( $keys );
} );

it( 'keeps the English catalogue as its own keys', function (): void {
	foreach ( socialMediaCatalogue( 'en' ) as $key => $value ) {
		expect( $value )->toBe( $key );
	}
} );

it( 'translates every English key', function ( string $locale ): void {
	$other = socialMediaCatalogue( $locale );

	expect( array_keys( $other ) )->toBe( array_keys( socialMediaCatalogue( 'en' ) ) );

	foreach ( $other as $key => $value ) {
		expect( $value )->toBeString()->not->toBe( '', $key );
	}
} )->with( SOCIAL_MEDIA_TRANSLATED_LOCALES );

it( 'keeps every placeholder', function ( string $locale ): void {
	foreach ( socialMediaCatalogue( $locale ) as $key => $value ) {
		foreach ( explode( '|', $value ) as $segment ) {
			$expected = array_values( array_filter(
				socialMediaPlaceholders( $key ),
				// A plural segment may spell out its number instead of using :count.
				static fn ( string $token ): bool => ':count' !== $token || 1 === socialMediaPluralSegments( $locale, $key ),
			) );

			expect( array_values( array_diff( $expected, socialMediaPlaceholders( $segment ) ) ) )->toBe( [], $locale . ': ' . $key )
				->and( array_values( array_diff( socialMediaPlaceholders( $segment ), socialMediaPlaceholders( $key ) ) ) )->toBe( [], $locale . ': ' . $key );
		}
	}
} )->with( [ 'en', ...SOCIAL_MEDIA_TRANSLATED_LOCALES ] );

it( 'gives plural strings every form and chooses one for 0, 1 and many', function ( string $locale ): void {
	app()->setLocale( $locale );

	$plurals = array_filter( socialMediaCatalogue( $locale ), static fn ( string $key ): bool => str_contains( $key, '|' ), ARRAY_FILTER_USE_KEY );

	expect( $plurals )->not->toBeEmpty();

	foreach ( $plurals as $key => $value ) {
		expect( count( explode( '|', $value ) ) )->toBe( socialMediaPluralSegments( $locale, $key ), $locale . ': ' . $key );

		foreach ( [ 0, 1, 5, 11, 100 ] as $count ) {
			$chosen = trans_choice( $key, $count, [ 'host' => 'example.social', 'max' => 3, 'reason' => 'x' ] );

			expect( $chosen )->not->toContain( '|' )->not->toContain( ':count' );

			// Arabic's zero, one and two forms may spell the number out.
			if ( str_contains( $key, ':count' ) && ( 'ar' !== $locale || $count > 2 ) ) {
				expect( $chosen )->toContain( (string) $count );
			}
		}
	}
} )->with( [ 'en', ...SOCIAL_MEDIA_TRANSLATED_LOCALES ] );

it( 'loads the catalogues into the translator', function ( string $locale, string $key ): void {
	app()->setLocale( $locale );

	expect( __( $key ) )->toBe( socialMediaCatalogue( $locale )[ $key ] )
		->and( __( $key ) )->not->toBe( $key );
} )->with( SOCIAL_MEDIA_TRANSLATED_LOCALES )->with( [ 'The post has no text.' ] );

it( 'lets a published catalogue override a string', function (): void {
	$path = app()->langPath( 'vendor/social-media' );
	@mkdir( $path, 0777, true );
	file_put_contents( $path . '/es.json', json_encode( [ 'The post has no text.' => 'Sin texto.' ], JSON_THROW_ON_ERROR ) );

	try {
		app( 'translator' )->setLoaded( [] );
		app()->setLocale( 'es' );

		expect( __( 'The post has no text.' ) )->toBe( 'Sin texto.' );
	} finally {
		unlink( $path . '/es.json' );
		@rmdir( $path );
		app( 'translator' )->setLoaded( [] );
	}
} );
