<?php
/**
 * @package   AkeebaSocialLogin
 * @copyright Copyright (c)2016-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\Plugin\System\SocialLogin\Library\Helper;

defined('_JEXEC') || die();

/**
 * Reads the "Remember social login" option of the system plugin.
 */
abstract class RememberLogin
{
	/**
	 * Should social logins ask Joomla to remember the user? Defaults to no.
	 *
	 * @param   object|array  $plugin  What PluginHelper::getPlugin() returns; its params are a JSON string.
	 *
	 * @return  bool
	 */
	public static function isEnabled($plugin): bool
	{
		$params = is_object($plugin) ? json_decode((string) ($plugin->params ?? ''), true) : null;

		return is_array($params) && ($params['remember_login'] ?? 0) == 1;
	}
}
