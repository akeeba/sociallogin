<?php
/**
 * @package   AkeebaSocialLogin
 * @copyright Copyright (c)2016-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

/**
 * Additional stand-ins needed to load the abstract provider plugin and exercise its button and AJAX handlers.
 */

declare(strict_types=1);

namespace Joomla\CMS\Plugin
{
	if (!class_exists(CMSPlugin::class, false))
	{
		class CMSPlugin
		{
			public $application;

			public function getApplication()
			{
				return $this->application;
			}
		}
	}
}

namespace Joomla\Event
{
	if (!interface_exists(SubscriberInterface::class, false))
	{
		interface SubscriberInterface
		{
		}
	}

	if (!class_exists(Event::class, false))
	{
		class Event
		{
			public function __construct(private array $arguments = [])
			{
			}

			public function getArguments(): array
			{
				return $this->arguments;
			}

			public function getArgument($name, $default = null)
			{
				return $this->arguments[$name] ?? $default;
			}

			public function setArgument($name, $value): void
			{
				$this->arguments[$name] = $value;
			}
		}
	}
}

namespace Joomla\Database
{
	if (!interface_exists(DatabaseAwareInterface::class, false))
	{
		interface DatabaseAwareInterface
		{
		}
	}

	if (!trait_exists(DatabaseAwareTrait::class, false))
	{
		trait DatabaseAwareTrait
		{
		}
	}
}

namespace Joomla\CMS\Log
{
	if (!class_exists(Log::class, false))
	{
		class Log
		{
			public const ERROR = 8;
			public const NOTICE = 32;
			public const INFO = 64;
			public const DEBUG = 128;

			public static function add(...$args): void
			{
			}
		}
	}
}

namespace Joomla\CMS\Uri
{
	if (!class_exists(Uri::class, false))
	{
		class Uri
		{
			public static function base(): string
			{
				return 'https://www.example.com/';
			}

			public static function isInternal($url): bool
			{
				return str_starts_with($url, self::base());
			}

			public static function getInstance(): self
			{
				return new self();
			}

			public function toString(array $parts = []): string
			{
				return 'https://www.example.com/some-page';
			}
		}
	}
}

namespace Joomla\CMS\Language
{
	if (!class_exists(Text::class, false))
	{
		class Text
		{
			public static function _(string $key): string
			{
				return $key;
			}
		}
	}
}

namespace Joomla\CMS\HTML
{
	if (!class_exists(HTMLHelper::class, false))
	{
		class HTMLHelper
		{
			public static function image(...$args): string
			{
				return '<img>';
			}
		}
	}
}
