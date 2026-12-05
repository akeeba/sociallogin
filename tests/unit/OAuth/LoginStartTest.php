<?php
/**
 * @package   AkeebaSocialLogin
 * @copyright Copyright (c)2016-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

declare(strict_types=1);

namespace Akeeba\SocialLogin\Tests\Unit\OAuth;

use Akeeba\Plugin\System\SocialLogin\Features\ButtonInjection;
use Akeeba\Plugin\System\SocialLogin\Library\Data\UserData;
use Akeeba\Plugin\System\SocialLogin\Library\OAuth\OAuth2Client;
use Akeeba\Plugin\System\SocialLogin\Library\Plugin\AbstractPlugin;
use Akeeba\SocialLogin\Tests\Unit\Fixtures\FakeInput;
use Akeeba\SocialLogin\Tests\Unit\Fixtures\FakeSession;
use Joomla\CMS\Application\CMSApplication;
use Joomla\Event\Event;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Fixtures/JoomlaStubs.php';
require_once __DIR__ . '/../Fixtures/PluginStubs.php';

/**
 * Pages with login buttons may be served from a full page cache or a CDN (gh-157). Therefore the buttons of the
 * frontend must not carry anything bound to the session of whoever rendered the page: the OAuth state has to be
 * created when the button is clicked.
 */
class LoginStartTest extends TestCase
{
	protected function setUp(): void
	{
		$library = dirname(__DIR__, 3) . '/plugins/system/sociallogin/src/Library';

		require_once dirname($library) . '/Features/ButtonInjection.php';
		require_once $library . '/Helper/ReturnUrl.php';
		require_once $library . '/OAuth/OAuth2Client.php';
		require_once $library . '/Plugin/LoginTrait.php';
		require_once $library . '/Plugin/AddLoggerTrait.php';
		require_once $library . '/Plugin/RunPluginsTrait.php';
		require_once $library . '/Plugin/AbstractPlugin.php';
	}

	private function makeApplication(bool $admin = false): CMSApplication
	{
		$app          = new CMSApplication();
		$app->admin   = $admin;
		$app->session = new FakeSession();
		$app->input   = new FakeInput();

		return $app;
	}

	private function makePlugin(CMSApplication $app, bool $setUp = true): AbstractPlugin
	{
		$plugin = new class extends AbstractPlugin {
			public function __construct()
			{
				$this->integrationName = 'example';
			}

			public function configure(): void
			{
				$this->appId     = 'abc';
				$this->appSecret = 'def';
			}

			protected function getConnector(): object
			{
				return new OAuth2Client(
					['authurl' => 'https://provider.example.net/auth', 'clientid' => 'abc'],
					new \stdClass(),
					$this->getApplication()->getInput(),
					$this->getApplication()
				);
			}

			protected function getSocialNetworkProfileInformation(object $connector): ?array
			{
				return null;
			}

			protected function mapSocialProfileToUserData(array $socialProfile): UserData
			{
				return new UserData();
			}
		};

		$plugin->application = $app;

		if ($setUp)
		{
			$plugin->configure();
		}

		return $plugin;
	}

	private function renderLoginButtonURL(
		AbstractPlugin $plugin, ?string $loginURL = null, ?string $failureURL = null
	): string
	{
		$event = new Event([$loginURL, $failureURL]);
		$plugin->onSocialLoginGetLoginButton($event);

		return $event->getArgument('result')[0]['link'];
	}

	private function queryOf(string $url): array
	{
		parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

		return $query;
	}

	public function testRenderingAFrontendButtonCreatesNothingBoundToTheSession(): void
	{
		$app = $this->makeApplication();
		$url = $this->renderLoginButtonURL($this->makePlugin($app));

		$this->assertSame(
			$url,
			$this->renderLoginButtonURL($this->makePlugin($this->makeApplication())),
			'Every visitor of a cached page gets the same HTML; the button must be the same for all of them.'
		);
		$this->assertArrayNotHasKey('state', $this->queryOf($url));
		$this->assertNull($app->session->get('plg_system_sociallogin.oauthStates'));
	}

	public function testClickingACachedButtonCreatesTheStateInTheVisitorsSession(): void
	{
		// One visitor builds the page...
		$url = $this->renderLoginButtonURL($this->makePlugin($this->makeApplication()));

		// ...and another one gets it from the cache and clicks the button.
		$visitor                 = $this->makeApplication();
		$visitor->input->request = $this->queryOf($url);
		$this->makePlugin($visitor)->onSocialLoginAjax();

		$this->assertCount(1, $visitor->redirects);
		$this->assertStringStartsWith('https://provider.example.net/auth?', $visitor->redirects[0]);
		$this->assertFalse($visitor->cacheable, 'The redirect carries the state; it must never be cached.');

		$state = $this->queryOf($visitor->redirects[0])['state'];

		$this->assertArrayHasKey($state, $visitor->session->get('plg_system_sociallogin.oauthStates'));
	}

	public function testStartRequestKeepsTheStoredReturnURLs(): void
	{
		$app = $this->makeApplication();
		$url = $this->renderLoginButtonURL($this->makePlugin($app));

		$app->input->request = $this->queryOf($url);
		$this->makePlugin($app)->onSocialLoginAjax();

		$this->assertSame('https://www.example.com/some-page', $app->session->get('plg_sociallogin_example.loginUrl'));
	}

	/**
	 * A visitor of a cached page never ran the code which stores the return URLs in the session.
	 */
	private function clickAsAnotherVisitor(string $url): CMSApplication
	{
		$visitor                 = $this->makeApplication();
		$visitor->input->request = $this->queryOf($url);
		$this->makePlugin($visitor)->onSocialLoginAjax();

		return $visitor;
	}

	public function testVisitorOfACachedPageReturnsToThatPage(): void
	{
		$visitor = $this->clickAsAnotherVisitor(
			$this->renderLoginButtonURL($this->makePlugin($this->makeApplication()))
		);

		$this->assertSame('https://www.example.com/some-page', $visitor->session->get('plg_sociallogin_example.loginUrl'));
		$this->assertSame('https://www.example.com/some-page', $visitor->session->get('plg_sociallogin_example.failureUrl'));
	}

	public function testSeparateFailureURLIsKept(): void
	{
		$visitor = $this->clickAsAnotherVisitor(
			$this->renderLoginButtonURL($this->makePlugin($this->makeApplication()), '/welcome', '/sorry')
		);

		$this->assertSame('/welcome', $visitor->session->get('plg_sociallogin_example.loginUrl'));
		$this->assertSame('/sorry', $visitor->session->get('plg_sociallogin_example.failureUrl'));
	}

	public function testForeignReturnURLInACraftedLinkIsIgnored(): void
	{
		$app                 = $this->makeApplication();
		$app->input->request = [
			'akstart' => 1,
			'return'  => rtrim(strtr(base64_encode('https://evil.example.net/'), '+/', '-_'), '='),
		];
		$this->makePlugin($app)->onSocialLoginAjax();

		$this->assertNull($app->session->get('plg_sociallogin_example.loginUrl'));
		$this->assertNull($app->session->get('plg_sociallogin_example.failureUrl'));
	}

	/**
	 * An administrator may send users to another site after login. This does not travel in the button's address; it
	 * only works through the session, as before.
	 */
	public function testForeignReturnURLSetWhileRenderingStaysInTheSession(): void
	{
		$app = $this->makeApplication();
		$url = $this->renderLoginButtonURL($this->makePlugin($app), 'https://partner.example.net/welcome');

		$this->assertArrayNotHasKey('return', $this->queryOf($url));

		$app->input->request = $this->queryOf($url);
		$this->makePlugin($app)->onSocialLoginAjax();

		$this->assertSame('https://partner.example.net/welcome', $app->session->get('plg_sociallogin_example.loginUrl'));
	}

	private function returnURLOfCoreLoginButtons(CMSApplication $app): ?string
	{
		$injector = new class {
			use ButtonInjection;

			public $application;

			public function getApplication()
			{
				return $this->application;
			}
		};

		$injector->application = $app;

		return (new \ReflectionMethod($injector, 'getReturnURLFromBackTrace'))->invoke($injector);
	}

	/**
	 * Joomla remembers in the session which page a guest was turned away from. A cached page must not hand that to
	 * other visitors.
	 */
	public function testRenderersIntendedDestinationDoesNotGoIntoFrontendButtons(): void
	{
		$app            = $this->makeApplication();
		$app->userState = ['users.login.form.data' => ['return' => 'https://www.example.com/members-only']];

		$this->assertNull($this->returnURLOfCoreLoginButtons($app));
	}

	public function testBackendButtonsKeepUsingTheIntendedDestination(): void
	{
		$app            = $this->makeApplication(true);
		$app->userState = ['users.login.form.data' => ['return' => 'https://www.example.com/members-only']];

		$this->assertSame('https://www.example.com/members-only', $this->returnURLOfCoreLoginButtons($app));
	}

	public function testClickingVisitorsIntendedDestinationTakesPriority(): void
	{
		$url = $this->renderLoginButtonURL($this->makePlugin($this->makeApplication()), '/welcome', '/sorry');

		$visitor                 = $this->makeApplication();
		$visitor->input->request = $this->queryOf($url);
		$visitor->userState      = ['users.login.form.data' => ['return' => 'https://www.example.com/members-only']];
		$this->makePlugin($visitor)->onSocialLoginAjax();

		$this->assertSame('https://www.example.com/members-only', $visitor->session->get('plg_sociallogin_example.loginUrl'));
		$this->assertSame('/sorry', $visitor->session->get('plg_sociallogin_example.failureUrl'));
	}

	public function testForeignIntendedDestinationIsIgnored(): void
	{
		$url = $this->renderLoginButtonURL($this->makePlugin($this->makeApplication()), '/welcome');

		$visitor                 = $this->makeApplication();
		$visitor->input->request = $this->queryOf($url);
		$visitor->userState      = ['users.login.form.data' => ['return' => 'https://evil.example.net/']];
		$this->makePlugin($visitor)->onSocialLoginAjax();

		$this->assertSame('/welcome', $visitor->session->get('plg_sociallogin_example.loginUrl'));
	}

	public function testStartRequestOfAnUnconfiguredPluginDoesNotGoToTheProvider(): void
	{
		$app                 = $this->makeApplication();
		$app->input->request = ['akstart' => 1];
		$this->makePlugin($app, false)->onSocialLoginAjax();

		$this->assertSame(['https://www.example.com/'], $app->redirects);
		$this->assertNull($app->session->get('plg_system_sociallogin.oauthStates'));
	}

	public function testBackendButtonsStillPointAtTheProvider(): void
	{
		// The backend login page is never cached, and its guests may only reach URLs Admin Tools lets through.
		$url = $this->renderLoginButtonURL($this->makePlugin($this->makeApplication(true)));

		$this->assertStringStartsWith('https://provider.example.net/auth?', $url);
		$this->assertStringStartsWith('admin-', $this->queryOf($url)['state']);
	}
}
