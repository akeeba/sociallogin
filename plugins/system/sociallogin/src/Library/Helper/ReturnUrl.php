<?php
/**
 *  @package   AkeebaSocialLogin
 *  @copyright Copyright (c)2016-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 *  @license   GNU General Public License version 3, or later
 */

namespace Akeeba\Plugin\System\SocialLogin\Library\Helper;

// Protect from unauthorized access
defined('_JEXEC') || die();

/**
 * Return URLs carried in the address of a login button.
 *
 * Anyone can craft such an address, therefore only URLs of this site are accepted. Joomla's Uri::isInternal() is not
 * suitable: it rejects root-relative paths, and accepts a bare host which is merely a prefix of the site's own.
 *
 * @since  4.11.2
 */
final class ReturnUrl
{
	/**
	 * Encode a URL for use as a query string parameter.
	 *
	 * Uses the URL-safe Base64 alphabet. Joomla rebuilds query strings URL-decoded (e.g. when the language filter
	 * redirects), which would turn a "+" into a space.
	 *
	 * @param   string  $url  The URL
	 *
	 * @return  string
	 *
	 * @since   4.11.2
	 */
	public static function encode(string $url): string
	{
		return rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
	}

	/**
	 * Decode a URL encoded with encode().
	 *
	 * @param   string  $encoded   The encoded URL
	 * @param   string  $siteBase  The site's base URL, e.g. https://www.example.com/sub/
	 *
	 * @return  string|null  The URL. NULL when it cannot be decoded or does not belong to this site.
	 *
	 * @since   4.11.2
	 */
	public static function decode(string $encoded, string $siteBase): ?string
	{
		$url = base64_decode(strtr($encoded, '-_', '+/'), true);

		return ($url !== false && self::isLocal($url, $siteBase)) ? $url : null;
	}

	/**
	 * Does this URL point inside this site?
	 *
	 * Accepted are absolute http(s) URLs and root-relative paths under the site's base path, and non-SEF URLs starting
	 * with index.php. Anything a browser might read differently than PHP does is rejected.
	 *
	 * @param   string  $url       The URL to check
	 * @param   string  $siteBase  The site's base URL, e.g. https://www.example.com/sub/
	 *
	 * @return  bool
	 *
	 * @since   4.11.2
	 */
	public static function isLocal(string $url, string $siteBase): bool
	{
		// No control characters, spaces, backslashes (browsers treat them as slashes), quotes or angle brackets.
		if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\"\'<>]/', $url))
		{
			return false;
		}

		$path = (string) preg_split('/[?#]/', $url, 2)[0];

		// No dot segments; they could climb out of the site's folder.
		if (preg_match('#(^|/)(\.|%2e){1,2}(/|$)#i', $path))
		{
			return false;
		}

		if (preg_match('#^index\.php($|[/?\#])#', $url))
		{
			return true;
		}

		$base     = parse_url($siteBase);
		$basePath = rtrim($base['path'] ?? '', '/') . '/';

		if (preg_match('#^https?://#i', $url))
		{
			$parts = parse_url($url);

			if ($parts === false || isset($parts['user']) || isset($parts['pass'])
			    || strcasecmp($parts['host'] ?? '', $base['host'] ?? '') !== 0
			    || self::port($parts) !== self::port($base))
			{
				return false;
			}

			$path = $parts['path'] ?? '/';
		}
		elseif (!str_starts_with($url, '/') || str_starts_with($url, '//'))
		{
			return false;
		}

		return str_starts_with(rtrim($path, '/') . '/', $basePath);
	}

	/**
	 * The non-default port of a parsed URL. The default ports of HTTP and HTTPS are treated as the same, as a site may
	 * be reachable over both.
	 *
	 * @param   array  $parts  The result of parse_url()
	 *
	 * @return  int|null
	 *
	 * @since   4.11.2
	 */
	private static function port(array $parts): ?int
	{
		$port = $parts['port'] ?? null;

		return in_array($port, [80, 443], true) ? null : $port;
	}
}
