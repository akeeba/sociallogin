<?php
/**
 * @package   AkeebaSocialLogin
 * @copyright Copyright (c)2016-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

declare(strict_types=1);

namespace Akeeba\SocialLogin\Tests\Unit\OAuth;

use Akeeba\Plugin\System\SocialLogin\Library\Helper\ReturnUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The return URL travels in the login button's address (gh-157). Anyone can craft such an address, so only URLs of this
 * site may be accepted; anything else would be an open redirect.
 */
class ReturnUrlTest extends TestCase
{
	private const BASE = 'https://www.example.com/sub/';

	protected function setUp(): void
	{
		require_once dirname(__DIR__, 3) . '/plugins/system/sociallogin/src/Library/Helper/ReturnUrl.php';
	}

	public static function localProvider(): array
	{
		return [
			'absolute'                => ['https://www.example.com/sub/some-page?a=1&b=2#c'],
			'host in different case'  => ['https://WWW.Example.com/sub/some-page'],
			'default port spelled out' => ['https://www.example.com:443/sub/some-page'],
			'root relative'           => ['/sub/some-page'],
			'non-SEF'                 => ['index.php?option=com_users&view=profile'],
		];
	}

	public static function foreignProvider(): array
	{
		return [
			'empty'                   => [''],
			'another host'            => ['https://evil.example.net/sub/'],
			'host prefix of ours'     => ['https://www.example.co'],
			'host suffixed to ours'   => ['https://www.example.com.evil.net/sub/'],
			'our URL in the path'     => ['https://evil.net/https://www.example.com/sub/'],
			'user info'               => ['https://www.example.com@evil.net/sub/'],
			'our host as user info'   => ['https://evil.net@www.example.com/sub/'],
			'another port'            => ['https://www.example.com:8443/sub/'],
			'protocol relative'       => ['//evil.net/sub/'],
			'backslashes'             => ['/\\evil.net/sub/'],
			'tab smuggling'           => ["/\t/evil.net/sub/"],
			'trailing newline'        => ["/sub/page\n"],
			'script scheme'           => ['javascript:alert(1)'],
			'data scheme'             => ['data:text/html,x'],
			'scheme without slashes'  => ['https:evil.net'],
			'bare host'               => ['evil.net/sub/'],
			'outside the site folder' => ['https://www.example.com/other-app/'],
			'relative outside folder' => ['/other-app/'],
			'dot segments'            => ['/sub/../other-app/'],
		];
	}

	#[DataProvider('localProvider')]
	public function testUrlsOfThisSiteSurviveTheRoundTrip(string $url): void
	{
		$encoded = ReturnUrl::encode($url);

		// Joomla rebuilds query strings URL-decoded, so the value must not need any URL encoding.
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $encoded);
		$this->assertSame($url, ReturnUrl::decode($encoded, self::BASE));
	}

	#[DataProvider('foreignProvider')]
	public function testOtherUrlsAreRejected(string $url): void
	{
		$this->assertFalse(ReturnUrl::isLocal($url, self::BASE));
		$this->assertNull(ReturnUrl::decode(ReturnUrl::encode($url), self::BASE));
	}

	public function testGarbageIsRejected(): void
	{
		$this->assertNull(ReturnUrl::decode('!!!not base64!!!', self::BASE));
		$this->assertNull(ReturnUrl::decode('', self::BASE));
	}
}
