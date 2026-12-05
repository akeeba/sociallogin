<?php
/**
 * @package   AkeebaSocialLogin
 * @copyright Copyright (c)2016-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

declare(strict_types=1);

namespace Akeeba\SocialLogin\Tests\Unit\Guards;

use Akeeba\Plugin\System\SocialLogin\Library\Helper\RememberLogin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The "Remember social login" option. PluginHelper::getPlugin() returns the plugin parameters as a JSON string.
 */
class RememberLoginTest extends TestCase
{
	protected function setUp(): void
	{
		require_once dirname(__DIR__, 3) . '/plugins/system/sociallogin/src/Library/Helper/RememberLogin.php';
	}

	public static function pluginProvider(): array
	{
		return [
			'enabled'            => [(object) ['params' => '{"remember_login":"1"}'], true],
			'disabled'           => [(object) ['params' => '{"remember_login":"0"}'], false],
			'never saved'        => [(object) ['params' => '{}'], false],
			'empty parameters'   => [(object) ['params' => ''], false],
			'plugin not found'   => [[], false],
		];
	}

	#[DataProvider('pluginProvider')]
	public function testOptionIsReadFromTheJsonParameters($plugin, bool $expected): void
	{
		$this->assertSame($expected, RememberLogin::isEnabled($plugin));
	}

	public function testLoginUsesTheHelper(): void
	{
		$source = file_get_contents(
			dirname(__DIR__, 3) . '/plugins/system/sociallogin/src/Library/Plugin/LoginTrait.php'
		);

		$this->assertStringContainsString(
			"RememberLogin::isEnabled(PluginHelper::getPlugin('system', 'sociallogin'))",
			$source
		);
	}
}
