<?php
/**
 *  @package   AkeebaSocialLogin
 *  @copyright Copyright (c)2016-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 *  @license   GNU General Public License version 3, or later
 */

namespace Akeeba\Plugin\System\SocialLogin\Library\Plugin;

// Protect from unauthorized access
defined('_JEXEC') || die();

use Akeeba\Plugin\System\SocialLogin\Library\Helper\DbQuery;
use Akeeba\Plugin\System\SocialLogin\Library\Helper\ReturnUrl;
use Exception;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Authentication\Authentication;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseAwareInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use Akeeba\Plugin\System\SocialLogin\Library\Data\PluginConfiguration;
use Akeeba\Plugin\System\SocialLogin\Library\Data\UserData;
use Akeeba\Plugin\System\SocialLogin\Library\Exception\Login\GenericMessage;
use Akeeba\Plugin\System\SocialLogin\Library\Exception\Login\LoginError;
use Joomla\Utilities\ArrayHelper;
use RuntimeException;

/**
 * Abstract Social Login plugin class
 */
abstract class AbstractPlugin extends CMSPlugin implements SubscriberInterface, DatabaseAwareInterface
{
	use LoginTrait;
	use AddLoggerTrait;
	use RunPluginsTrait;
	use DatabaseAwareTrait;

	/**
	 * OAuth application's ID
	 *
	 * @var   string
	 */
	protected $appId = '';

	/**
	 * OAuth application's secret key
	 *
	 * @var   string
	 */
	protected $appSecret = '';

	/**
	 * @since 4.0
	 * @var   string  Background color for the login and link/unlink buttons
	 *
	 */
	protected $bgColor = '#000000';

	/**
	 * Relative media URL to the image used in buttons, e.g. 'plg_sociallogin_foobar/my_logo.png'.
	 *
	 * @var   string
	 */
	protected string $buttonImage = '';

	/**
	 * When creating new users, am I allowed to bypass email verification if the social network reports the user as
	 * verified on their end?
	 *
	 * @var   bool
	 */
	protected bool $canBypassValidation = true;

	/**
	 * Allow the plugin to override Joomla's new user account registration flag. This is useful to prevent new user
	 * accounts from being created _unless_ they have a social network account and use it on your site (force new users
	 * to link their social media accounts).
	 *
	 * @var   bool
	 */
	protected bool $canCreateAlways = false;

	/**
	 * Can I use this integration to create new user accounts? This will happen when someone tries to log in through
	 * the social network but their social network account is not linked to a user account yet.
	 *
	 * @var   bool
	 */
	protected bool $canCreateNewUsers = false;

	/**
	 * Should I log in users who have not yet linked their social network account to their site account? THIS MAY BE
	 * DANGEROUS (impersonation risk), therefore it is disabled by default.
	 *
	 * @var   bool
	 */
	protected bool $canLoginUnlinked = false;

	/**
	 * The OAuth/Oauth2 connector object for this integration
	 *
	 * @var   object|null
	 */
	protected ?object $connector = null;

	/**
	 * @since 4.0
	 * @var   string  Foreground color for the login and link/unlink buttons
	 *
	 */
	protected string $fgColor = '#FFFFFF';

	/**
	 * The integration slug used by this plugin.
	 *
	 * @var   string
	 */
	protected string $integrationName = '';

	/**
	 * Should I output inline custom CSS in the page header to style this plugin's login, link and unlink buttons?
	 *
	 * @var   bool
	 */
	protected bool $useCustomCSS = true;

	/**
	 * CSS class for an icon. When non-empty, it is used instead of the `image` property.
	 *
	 * @var   string
	 * @since 4.6.0
	 */
	protected string $icon = '';

	/**
	 * Which Joomla! applications should this plugin be enabled for.
	 *
	 * @var   array|string[]
	 * @since 4.8.2
	 */
	protected array $enabledApplications = ['site', 'administrator'];

	/**
	 * Constructor. Loads the language files as well.
	 *
	 * @param   DispatcherInterface  &$subject  The object to observe
	 * @param   array                 $config   An optional associative array of configuration settings.
	 *                                          Recognized key values include 'name', 'group', 'params', 'language'
	 *                                          (this list is not meant to be comprehensive).
	 */
	public function __construct($subject, array $config = [])
	{
		parent::__construct($subject, $config);

		// Set the integration name from the plugin name (without the plg_sociallogin_ part, of course)
		$this->integrationName = $config['sociallogin.integrationName'] ?? $this->_name;
	}

	/**
	 * Return the event handles registered with this plugin
	 *
	 * NOTE ON RESULT HANDLING: The handlers below answer SocialLogin's *own* custom events
	 * (onSocialLoginGetLoginButton, onSocialLoginGetLinkButton). These are dispatched by
	 * RunPluginsTrait::runPlugins() as a mutable Joomla\CMS\Event\GenericEvent and the aggregated
	 * button definitions are read back via the `result` argument (`$event['result']`). They must
	 * therefore keep using `$event->setArgument('result', …)` and must NOT be switched to the
	 * ResultAwareInterface::addResult() pattern (see EventResultTrait), which would write to a
	 * different result store and silently break the button aggregation. The immutable-event concern
	 * (Joomla 6.0+) only applies to the *core* Joomla events handled in the system plugin.
	 *
	 * @return string[]
	 * @since  4.1.0
	 */
	public static function getSubscribedEvents(): array
	{
		return [
			'onSocialLoginGetLoginButton' => 'onSocialLoginGetLoginButton',
			'onSocialLoginGetLinkButton'  => 'onSocialLoginGetLinkButton',
			'onSocialLoginUnlink'         => 'onSocialLoginUnlink',
		];
	}

	/**
	 * Initialise the plugin
	 *
	 * @return void
	 * @since  4.3.0
	 */
	public function init(): void
	{
		// Load the language files
		$this->loadLanguage();

		// Register a debug log file writer
		$this->addLogger($this->integrationName);

		// Load the plugin options into properties
		$this->canLoginUnlinked    = $this->params->get('loginunlinked', 0) != 0;
		$this->canCreateNewUsers   = $this->params->get('createnew', 0) != 0;
		$this->canCreateAlways     = $this->params->get('forcenew', 1) != 0;
		$this->canBypassValidation = $this->params->get('bypassvalidation', 1) != 0;
		$this->useCustomCSS        = $this->params->get('customcss', 1) != 0;
		$this->appId               = $this->params->get('appid', '');
		$this->appSecret           = $this->params->get('appsecret', '');
		$this->bgColor             = $this->params->get('bgcolor', $this->bgColor);
		$this->fgColor             = $this->params->get('fgcolor', $this->fgColor);
		$this->enabledApplications = explode(
			',',
			$this->params->get('enabledapplications', 'site,administrator')
		);
		$this->enabledApplications = $this->enabledApplications ?: ['site', 'administrator'];
	}

	/**
	 * Handles the social network login callback, gets social network user information and performs the Social Login
	 * flow (including logging in non-linked users or creating a new user from the social media profile)
	 *
	 * @throws  Exception
	 * @noinspection PhpUnused
	 */
	public function onSocialLoginAjax(?Event $e = null): void
	{
		if (!$this->isAllowedInThisApplication())
		{
			return;
		}

		// Is this a click on a login button, as opposed to the callback from the social network?
		if ($this->getApplication()->getInput()->getInt('akstart', 0) === 1)
		{
			$this->startSocialLogin();

			return;
		}

		Log::add(
			'Begin handing of authentication callback',
			Log::DEBUG,
			'sociallogin.' . $this->integrationName
		);

		$session    = $this->getApplication()->getSession();
		$returnURL  = $session->get('plg_system_sociallogin.returnUrl', Uri::base());
		$loginUrl   = $session->get('plg_sociallogin_' . $this->integrationName . '.loginUrl', $returnURL);
		$failureUrl = $session->get('plg_sociallogin_' . $this->integrationName . '.failureUrl', $loginUrl);

		// Remove the return URLs from the session
		$session->set('plg_sociallogin_' . $this->integrationName . '.loginUrl', null);
		$session->set('plg_sociallogin_' . $this->integrationName . '.failureUrl', null);

		// Try to exchange the code with a token
		$app = $this->getApplication();

		/**
		 * Handle the login callback from the social network. There are three possibilities:
		 *
		 * 1. LoginError exception is thrown. We must go through Joomla's user plugins and let
		 *    them handle the login failure. They MAY change the error response. Then we report that error response to
		 *    the user while redirecting them to the error handler page.
		 *
		 * 2. GenericMessage exception is thrown. We must NOT go through the user
		 *    plugins, this is not a login error. Most likely we have to tell the user to validate their account.
		 *
		 * 3. No exception is thrown. Proceed to the login success page ($loginUrl).
		 */
		try
		{
			try
			{
				Log::add(
					'Receive token from the social network',
					Log::INFO,
					'sociallogin.' . $this->integrationName
				);

				[$token, $connector] = $this->getToken();

				if ($token === false)
				{
					Log::add(
						'Received token from social network is invalid or the user has declined application authorization',
						Log::ERROR,
						'sociallogin.' . $this->integrationName
					);

					$errorMessage = Text::_(sprintf('PLG_SOCIALLOGIN_%s_ERROR_NOT_LOGGED_IN_FB', $this->integrationName));

					if (defined('JDEBUG') && JDEBUG)
					{
						$error = $this->getapplication()->getInput()->getString('error_description', '');

						if (!empty($error))
						{
							$errorMessage .= " " . htmlspecialchars($error, ENT_QUOTES, 'UTF-8');
						}
					}

					throw new LoginError($errorMessage);
				}

				// Get information about the user from the social network
				Log::add(
					'Retrieving social network profile information',
					Log::INFO,
					'sociallogin.' . $this->integrationName
				);

				$socialUserProfile = $this->getSocialNetworkProfileInformation($connector);

				if (!is_array($socialUserProfile))
				{
					throw new RuntimeException('Social network did not return valid profile information. Did you cancel the login?');
				}
			}
			catch (Exception $e)
			{
				/**
				 * The exception message may contain the raw response body returned by the social network. That body is
				 * provider–controlled data which must not be displayed to the user, or written to the log files of a
				 * production site. Log it for troubleshooting at DEBUG level only, stripping CR/LF characters to
				 * prevent log forging. The detailed message is only shown to the user when the site's debug mode is
				 * enabled; otherwise the user gets a generic, non-sensitive error message.
				 */
				$detailedMessage = str_replace(["\r", "\n"], ' ', $e->getMessage());

				Log::add(
					sprintf(
						"Returning login error '%s'",
						$detailedMessage
					),
					Log::DEBUG,
					'sociallogin.' . $this->integrationName
				);

				if (!(defined('JDEBUG') && JDEBUG))
				{
					/**
					 * The generic message lives in the system plugin's language file, which is not necessarily loaded
					 * while a provider plugin handles the callback.
					 */
					$language = $app->getLanguage();
					$language->load('plg_system_sociallogin', JPATH_ADMINISTRATOR)
					|| $language->load('plg_system_sociallogin', JPATH_PLUGINS . '/system/sociallogin');
				}

				$publicMessage = (defined('JDEBUG') && JDEBUG)
					? $e->getMessage()
					: Text::_('PLG_SYSTEM_SOCIALLOGIN_ERR_LOGINFAILED');

				throw new LoginError($publicMessage);
			}

			Log::add(
				sprintf(
					'Retrieved information: %s',
					ArrayHelper::toString($socialUserProfile)
				),
				Log::DEBUG,
				'sociallogin.' . $this->integrationName
			);

			// The data used to log in or create a user
			$userData = $this->mapSocialProfileToUserData($socialUserProfile);

			// Options which control login and user account creation
			$pluginConfiguration                      = new PluginConfiguration();
			$pluginConfiguration->canLoginUnlinked    = $this->canLoginUnlinked;
			$pluginConfiguration->canCreateAlways     = $this->canCreateAlways;
			$pluginConfiguration->canCreateNewUsers   = $this->canCreateNewUsers;
			$pluginConfiguration->canBypassValidation = $this->canBypassValidation;

			/**
			 * Data to save to the user profile. The first row is the primary key which links the Joomla! user account to
			 * the social media account.
			 */
			$userProfileData = [
				'userid'     => $userData->id,
				'token'      => json_encode($token),
				'pictureUrl' => $this->getPictureUrl($socialUserProfile),
			];

			if (empty($userProfileData['pictureUrl']))
			{
				unset($userProfileData['pictureUrl']);
			}

			// Never write the access token itself to the log. A non-sensitive fingerprint is enough for troubleshooting.
			$logProfileData = $userProfileData;

			if (isset($logProfileData['token']))
			{
				$tokenJson = (string) $logProfileData['token'];

				$logProfileData['token'] = sprintf(
					'[redacted: %d characters, SHA-256 %s…]',
					strlen($tokenJson),
					substr(hash('sha256', $tokenJson), 0, 8)
				);
			}

			Log::add(
				sprintf(
					'Calling Social Login login handler with the following information: %s',
					ArrayHelper::toString($logProfileData)
				),
				Log::DEBUG,
				'sociallogin.' . $this->integrationName
			);

			$this->handleSocialLogin($this->integrationName, $pluginConfiguration, $userData, $userProfileData);
		}
		catch (LoginError  $e)
		{
			// Log failed login
			$response                = $this->getAuthenticationResponseObject();
			$response->status        = Authentication::STATUS_UNKNOWN;
			$response->error_message = $e->getMessage();

			Log::add(
				sprintf(
					"Received login failure. Message: %s",
					$e->getMessage()
				),
				Log::ERROR,
				'sociallogin.' . $this->integrationName
			);

			// This also enqueues the login failure message for display after redirection. Look for JLog in that method.
			$this->processLoginFailure($response, $this->integrationName);

			$app->redirect($failureUrl);

			return;
		}
		catch (GenericMessage $e)
		{
			// Do NOT go through processLoginFailure. This is NOT a login failure.
			Log::add(
				sprintf(
					'Report non-login failure message to user: %s',
					$e->getMessage()
				),
				Log::NOTICE,
				'sociallogin.' . $this->integrationName
			);

			Log::add(
				sprintf(
					'Redirecting to %s',
					$failureUrl
				),
				Log::DEBUG,
				'sociallogin.' . $this->integrationName
			);

			$app->enqueueMessage($e->getMessage(), 'info');
			$app->redirect($failureUrl);

			return;
		}

		Log::add(
			sprintf(
				'Successful login. Redirecting to %s',
				$loginUrl
			),
			Log::INFO,
			'sociallogin.' . $this->integrationName
		);

		$app->redirect($loginUrl);
	}

	/**
	 * Get the information required to render a link / unlink account button
	 *
	 * @return  void
	 *
	 * @throws  Exception
	 * @noinspection PhpUnused
	 */
	public function onSocialLoginGetLinkButton(Event $event)
	{
		if (!$this->isAllowedInThisApplication())
		{
			return;
		}

		/**
		 * @var   User $user The user to be linked / unlinked
		 */
		[$user] = array_values($event->getArguments());
		$result = $event->getArgument('result') ?: [];
		$result = is_array($result) ? $result : [$result];

		// Make sure we are properly set up
		if (!$this->isProperlySetUp())
		{
			return;
		}

		if (empty($user))
		{
			$user = $this->getApplication()->getIdentity();
		}

		// Get the return URL
		$returnURL = Uri::getInstance()->toString([
			'scheme', 'user', 'pass', 'host', 'port', 'path', 'query', 'fragment',
		]);

		// Save the return URL and user ID into the session
		$session = $this->getApplication()->getSession();
		$session->set('plg_system_sociallogin.returnUrl', $returnURL);

		// Only the most recently rendered link / unlink target may be acted upon. If the session holds the ID of a
		// different user –a leftover from a previously viewed profile– clear the stale target before stashing the new one.
		$stashedUserId = $session->get('plg_system_sociallogin.userID', null);

		if (!empty($stashedUserId) && ((int) $stashedUserId != (int) $user->id))
		{
			$session->set('plg_system_sociallogin.userID', null);
		}

		$session->set('plg_system_sociallogin.userID', $user->id);

		if ($this->isLinked($user))
		{
			$token     = $session->getToken();
			$unlinkURL = Uri::base() . 'index.php?option=com_ajax&group=system&plugin=sociallogin&format=raw&akaction=unlink&encoding=redirect&slug=' . $this->integrationName;

			// Render an unlink button
			$result[] = [
				// The name of the plugin rendering this button. Used for customized JLayouts.
				'slug'      => $this->integrationName,
				// The type of the button: 'link' or 'unlink'
				'type'      => 'unlink',
				// The URL the button submits to. The unlink action must be carried out with a POST request, so
				// the default layout renders a form using this URL as its action.
				'link'      => $unlinkURL,
				// The anti-CSRF session token. Rendered as a hidden form field by the default layout; never
				// appended to the URL, so it cannot leak through the page address.
				'token'     => $token,
				// The tooltip of the anchor tag.
				'tooltip'   => Text::_(sprintf('PLG_SOCIALLOGIN_%s_UNLINK_DESC', $this->integrationName)),
				// What to put inside the anchor tag. Leave empty to put the image returned by onSocialLoginGetIntegration.
				'label'     => Text::_(sprintf('PLG_SOCIALLOGIN_%s_UNLINK_LABEL', $this->integrationName)),
				// The image to use if there is no icon class
				'img'       => HTMLHelper::image($this->buttonImage, '', [], true),
				// Raw button image URL
				'rawimage'  => $this->buttonImage,
				// Icon class
				'icon'      => $this->icon,
				// Background and foreground color
				'bgColor'   => $this->bgColor,
				'fgColor'   => $this->fgColor,
				'customCSS' => $this->useCustomCSS,
			];

			$event->setArgument('result', $result);

			return;
		}

		// Make sure we return to the same profile edit page
		$loginURL = Uri::getInstance()->toString([
			'scheme', 'user', 'pass', 'host', 'port', 'path', 'query', 'fragment',
		]);
		$session->set('plg_sociallogin_' . $this->integrationName . '.loginUrl', $loginURL);
		$session->set('plg_sociallogin_' . $this->integrationName . '.failureUrl', $loginURL);

		$result[] = [
			// The name of the plugin rendering this button. Used for customized JLayouts.
			'slug'      => $this->integrationName,
			// The type of the button: 'link' or 'unlink'
			'type'      => 'link',
			// The href attribute for the anchor tag.
			'link'      => $this->getLinkButtonURL(),
			// The tooltip of the anchor tag.
			'tooltip'   => Text::_(sprintf('PLG_SOCIALLOGIN_%s_LINK_DESC', $this->integrationName)),
			// What to put inside the anchor tag. Leave empty to put the image returned by onSocialLoginGetIntegration.
			'label'     => Text::_(sprintf('PLG_SOCIALLOGIN_%s_LINK_LABEL', $this->integrationName)),
			// The image to use if there is no icon class
			'img'       => HTMLHelper::image($this->buttonImage, '', [], true),
			// Raw button image URL
			'rawimage'  => $this->buttonImage,
			// Icon class
			'icon'      => $this->icon,
			// Background and foreground color
			'bgColor'   => $this->bgColor,
			'fgColor'   => $this->fgColor,
			'customCSS' => $this->useCustomCSS,
		];

		$event->setArgument('result', $result);
	}

	/**
	 * Get the information required to render a login / link account button
	 *
	 * @return  void
	 *
	 * @throws  Exception
	 * @noinspection PhpUnused
	 */
	public function onSocialLoginGetLoginButton(Event $event)
	{
		if (!$this->isAllowedInThisApplication())
		{
			return;
		}

		/**
		 * @var   string $loginURL   The URL to be redirected to upon successful login / account link
		 * @var   string $failureURL The URL to be redirected to on error
		 */
		[$loginURL, $failureURL] = array_values($event->getArguments());
		$result = $event->getArgument('result') ?: [];
		$result = is_array($result) ? $result : [$result];

		// Make sure we are properly set up
		if (!$this->isProperlySetUp())
		{
			return;
		}

		// If there's no return URL use the current URL
		if (empty($loginURL))
		{
			$loginURL = Uri::getInstance()->toString([
				'scheme', 'user', 'pass', 'host', 'port', 'path', 'query', 'fragment',
			]);
		}

		// If there's no failure URL use the same as the regular return URL
		if (empty($failureURL))
		{
			$failureURL = $loginURL;
		}

		// Save the return URLs into the session
		$session = $this->getApplication()->getSession();
		$session->set('plg_sociallogin_' . $this->integrationName . '.loginUrl', $loginURL);
		$session->set('plg_sociallogin_' . $this->integrationName . '.failureUrl', $failureURL);

		$result[] = [
			// The name of the plugin rendering this button. Used for customized JLayouts.
			'slug'      => $this->integrationName,
			// The href attribute for the anchor tag.
			'link'      => $this->getLoginStartURL($loginURL, $failureURL),
			// The tooltip of the anchor tag.
			'tooltip'   => Text::_(sprintf('PLG_SOCIALLOGIN_%s_LOGIN_DESC', $this->integrationName)),
			// What to put inside the anchor tag. Leave empty to put the image returned by onSocialLoginGetIntegration.
			'label'     => Text::_(sprintf('PLG_SOCIALLOGIN_%s_LOGIN_LABEL', $this->integrationName)),
			// The image to use if there is no icon class
			'img'       => HTMLHelper::image($this->buttonImage, '', [], true),
			// Raw button image URL
			'rawimage'  => $this->buttonImage,
			// Icon class
			'icon'      => $this->icon,
			// Background and foreground color
			'bgColor'   => $this->bgColor,
			'fgColor'   => $this->fgColor,
			'customCSS' => $this->useCustomCSS,
		];

		$event->setArgument('result', $result);
	}

	/**
	 * Unlink a user account from a social login integration
	 *
	 * @return  void
	 * @noinspection PhpUnused
	 */
	public function onSocialLoginUnlink(Event $event)
	{
		if (!$this->isAllowedInThisApplication())
		{
			return;
		}

		/**
		 * @var   string    $slug The integration to unlink from
		 * @var   User|null $user The user to unlink, null to use the current user
		 */
		[$slug, $user] = array_values($event->getArguments());

		// Make sure we are properly set up
		if (!$this->isProperlySetUp())
		{
			return;
		}

		// Make sure it's our integration
		if ($slug != $this->integrationName)
		{
			return;
		}

		// Make sure we have a user
		if (is_null($user))
		{
			$user = $this->getApplication()->getIdentity();
		}

		$this->removeUserProfileData($user->id, 'sociallogin.' . $this->integrationName);
	}

	/**
	 * Returns the OAuth/OAuth2 connector object used by this integration.
	 *
	 * @return  object
	 *
	 * @throws  Exception
	 */
	protected abstract function getConnector(): object;

	/**
	 * Return the URL for the link button
	 *
	 * @return  string
	 *
	 * @throws  Exception
	 */
	protected function getLinkButtonURL(): string
	{
		return $this->getLoginButtonURL();
	}

	/**
	 * Return the URL for the login button
	 *
	 * @return  string
	 *
	 * @throws  Exception
	 */
	protected function getLoginButtonURL(): string
	{
		// Get a Facebook OAUth2 connector object and retrieve the URL
		$connector = $this->getConnector();

		if ($this->getApplication()->isClient('administrator'))
		{
			$connector->setOption('admin', true);
		}

		return $connector->createUrl();
	}

	/**
	 * Return the URL to put on the login button.
	 *
	 * The social network's authorization URL carries values bound to the current session (the OAuth state, Apple's
	 * nonce). The frontend's pages may be served from a full page cache or a CDN, giving every visitor the HTML built
	 * for someone else. Therefore the frontend button points back to our own site, and the authorization URL is only
	 * created when the button is clicked (see startSocialLogin).
	 *
	 * The backend is never cached, so its buttons point straight to the social network.
	 *
	 * The return URLs are also part of the button's address, as a visitor of a cached page does not have them in their
	 * session.
	 *
	 * @param   string  $loginURL    Where to go after a successful login
	 * @param   string  $failureURL  Where to go after a failed login
	 *
	 * @return  string
	 *
	 * @throws  Exception
	 * @since   4.11.2
	 */
	protected function getLoginStartURL(string $loginURL, string $failureURL): string
	{
		if (!$this->getApplication()->isClient('site'))
		{
			return $this->getLoginButtonURL();
		}

		// No anti-CSRF token: a cached page would carry someone else's. The OAuth state protects the callback.
		$url = Uri::base() . 'index.php?option=com_ajax&group=sociallogin&plugin=' . $this->integrationName
		       . '&format=raw&akstart=1';

		// A URL outside our site (only an administrator may set one up) is not accepted from the address; see ReturnUrl.
		if (ReturnUrl::isLocal($loginURL, Uri::base()))
		{
			$url .= '&return=' . ReturnUrl::encode($loginURL);
		}

		if ($failureURL !== $loginURL && ReturnUrl::isLocal($failureURL, Uri::base()))
		{
			$url .= '&failure=' . ReturnUrl::encode($failureURL);
		}

		return $url;
	}

	/**
	 * Handle a click on a frontend login button: create the authorization URL, binding its single-use values to the
	 * visitor's own session, and redirect to the social network.
	 *
	 * @return  void
	 *
	 * @throws  Exception
	 * @since   4.11.2
	 */
	protected function startSocialLogin(): void
	{
		$app = $this->getApplication();

		// The redirection is unique to this visitor; no browser, proxy or CDN may cache it.
		$app->allowCache(false);

		if (!$this->isProperlySetUp())
		{
			$app->redirect(Uri::base());

			return;
		}

		$this->storeReturnURLs();

		$app->redirect($this->getLoginButtonURL());
	}

	/**
	 * Store the return URLs of the clicked login button into the session.
	 *
	 * The page the visitor was turned away from, if any, takes priority over the return URL in the button's address.
	 * Values which are missing, or point outside our site, leave whatever is in the session alone.
	 *
	 * @return  void
	 *
	 * @since   4.11.2
	 */
	private function storeReturnURLs(): void
	{
		$input   = $this->getApplication()->getInput();
		$session = $this->getApplication()->getSession();
		$return  = ReturnUrl::decode($input->getString('return', ''), Uri::base());

		// Where Joomla wanted to send this visitor when it asked them to log in.
		$intended = $this->getApplication()->getUserState('users.login.form.data', [])['return'] ?? '';

		if (is_string($intended) && ReturnUrl::isLocal($intended, Uri::base()))
		{
			$return = $intended;
		}

		$failure = ReturnUrl::decode($input->getString('failure', ''), Uri::base()) ?? $return;

		foreach (['loginUrl' => $return, 'failureUrl' => $failure] as $key => $url)
		{
			if ($url !== null)
			{
				$session->set('plg_sociallogin_' . $this->integrationName . '.' . $key, $url);
			}
		}
	}

	/**
	 * Return the user's profile picture URL given the social network profile fields retrieved with
	 * getSocialNetworkProfileInformation(). Return null if no such thing is supported.
	 *
	 * @param   array  $socialProfile  The raw social profile fields
	 *
	 * @return  string|null
	 * @noinspection PhpUnusedParameterInspection
	 */
	protected function getPictureUrl(array $socialProfile): ?string
	{
		return null;
	}

	/**
	 * Get the raw user profile information from the social network.
	 *
	 * @param   object  $connector  The internal connector object.
	 *
	 * @return  array|null
	 */
	protected abstract function getSocialNetworkProfileInformation(object $connector): ?array;

	/**
	 * Get the OAuth / OAuth2 token from the social network. Used in the onAjax* handler.
	 *
	 * @return  array|bool  False if we could not retrieve it. Otherwise [$token, $connector]
	 *
	 * @throws  Exception
	 */
	protected function getToken()
	{
		$oauthConnector = $this->getConnector();

		return [$oauthConnector->authenticate(), $oauthConnector];
	}

	/**
	 * Is the user linked to the social login account?
	 *
	 * @param   User|null  $user  The user account we are checking
	 *
	 * @return  bool
	 */
	protected function isLinked(?User $user = null): bool
	{
		// Make sure we are set up
		if (!$this->isProperlySetUp())
		{
			return false;
		}

		return $this->isLinkedUser($this->integrationName, $user);
	}

	/**
	 * Is this integration properly set up and ready for use?
	 *
	 * @return  bool
	 */
	protected function isProperlySetUp(): bool
	{
		return !(empty($this->appId) || empty($this->appSecret));
	}

	/**
	 * Maps the raw social network profile fields retrieved with getSocialNetworkProfileInformation() into a UserData
	 * object we use in the Social Login library.
	 *
	 * @param   array  $socialProfile  The raw social profile fields
	 *
	 * @return  UserData
	 */
	protected abstract function mapSocialProfileToUserData(array $socialProfile): UserData;

	/**
	 * Delete all data with a common key name from the user profile table #__user_profiles.
	 *
	 * @param   int     $userId  The user ID to remove data from
	 * @param   string  $slug    Common prefix for all keys, e.g. 'sociallogin.mysocialnetwork'
	 */
	protected function removeUserProfileData(int $userId, string $slug)
	{
		// Make sure we have a user
		$user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($userId);

		// Cannot unlink data from a guest user
		if ($user->guest || empty($user->id))
		{
			return;
		}

		$db = $this->getDatabase();

		$query = DbQuery::create($db)
		            ->delete($db->qn('#__user_profiles'))
		            ->where($db->qn('user_id') . ' = ' . $db->q($userId))
		            ->where($db->qn('profile_key') . ' LIKE ' . $db->q($db->escape($slug . '.', true) . '%', true));
		$db->setQuery($query)->execute();
	}

	protected function isAllowedInThisApplication(): bool
	{
		return array_reduce(
			$this->enabledApplications,
			fn(bool $carry, string $appName) => $carry || $this->getApplication()->isClient($appName),
			false
		);
	}
}
