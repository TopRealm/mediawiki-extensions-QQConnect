<?php
/**
 * Helpers for normalizing a QQ nickname for storage and display.
 *
 * QQ's get_user_info endpoint returns the nickname as UTF-8, but it is not
 * reliably "clean":
 *  - Special characters that are unsafe in HTML (`&`, `<`, `>`, `"`, `'`) come
 *    back HTML-entity encoded, e.g. a nickname "Tom & Jerry" is returned as
 *    "Tom &amp; Jerry". Storing that raw value makes the page show the literal
 *    "&amp;" text instead of "&".
 *  - Some nicknames contain characters outside the BMP (emoji) or invalid /
 *    non-NFC UTF-8 sequences that make MediaWiki's HTML output escape them as
 *    numeric entities or drop them entirely.
 *
 * Both problems are fixed by decoding entities once (at fetch time) and by
 * sanitising the string into well-formed UTF-8 before it is written to the
 * database or rendered.
 */

namespace MediaWiki\Extension\QQConnect\Util;

use UtfNormal\Validator as UtfNormalValidator;

class NicknameNormalizer {

	/**
	 * Upper bound for a stored nickname, in bytes. The column is
	 * VARBINARY(255), so we must not exceed that (multi-byte characters are
	 * counted as their full byte length).
	 */
	private const MAX_BYTES = 255;

	/**
	 * Normalize a raw nickname as returned by the QQ Connect API.
	 *
	 * Safe to call on already-normalized values (it is idempotent for plain
	 * text that contains no entity-like sequences).
	 *
	 * @param string|null $nickname Raw value from the API (may be null).
	 * @return string A well-formed UTF-8 string, possibly empty.
	 */
	public static function normalize( ?string $nickname ): string {
		if ( $nickname === null || $nickname === '' ) {
			return '';
		}

		// QQ entity-encodes HTML-significant characters in the nickname. Decode
		// them so "&amp;" is stored/rendered as "&". ENT_QUOTES also handles
		// &#039; / &#39;, and ENT_HTML5 covers the named entities QQ may emit.
		$value = html_entity_decode( $nickname, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// A second pass catches double-encoded values (e.g. "&amp;amp;") that
		// some QQ edge cases produce. Guard against decoding plain text twice
		// by only running it when the first pass actually changed something and
		// the result still looks entity-encoded.
		if ( $value !== $nickname && str_contains( $value, '&' ) && preg_match( '/&(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#x[0-9a-fA-F]+);/', $value ) ) {
			$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		// Drop C0/C1 control characters (and DEL) which would otherwise be
		// rendered as invisible or broken glyphs. \x7F is DEL, \x80-\x9F are
		// C1 controls. Tab/newline are collapsed to a space by the regex below.
		$value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value ) ?? $value;

		// Collapse whitespace runs (including newlines/tabs) into single spaces.
		$value = preg_replace( '/\s+/u', ' ', $value ) ?? $value;
		$value = trim( $value );

		// Make sure the result is valid, NFC-normalized UTF-8. cleanUp()
		// replaces invalid byte sequences with U+FFFD rather than dropping them,
		// so a nickname is never silently truncated mid-character.
		$value = UtfNormalValidator::cleanUp( $value );

		return self::truncateBytes( $value );
	}

	/**
	 * Normalize a nickname read back from the database.
	 *
	 * Rows written before this normalizer existed may still hold entity-encoded
	 * or malformed values, so the display path normalizes too.
	 *
	 * @param string|null $nickname
	 * @return string
	 */
	public static function forDisplay( ?string $nickname ): string {
		return self::normalize( $nickname );
	}

	/**
	 * Truncate a string to at most $maxBytes bytes without splitting a
	 * multi-byte character.
	 *
	 * @param string $value
	 * @return string
	 */
	private static function truncateBytes( string $value ): string {
		if ( strlen( $value ) <= self::MAX_BYTES ) {
			return $value;
		}

		if ( function_exists( 'mb_strcut' ) ) {
			// mb_strcut cuts on a byte boundary but never splits a character.
			return trim( mb_strcut( $value, 0, self::MAX_BYTES, 'UTF-8' ) );
		}

		// Fallback: walk back from the byte limit to a character boundary.
		// A UTF-8 lead byte is 11xxxxxx; continuation bytes are 10xxxxxx.
		$cut = self::MAX_BYTES;
		while ( $cut > 0 && ( ord( $value[$cut] ) & 0xC0 ) === 0x80 ) {
			$cut--;
		}
		return trim( substr( $value, 0, $cut ) );
	}
}
