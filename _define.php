<?php

/**
 * @brief Accessible Captcha, an antispam filter plugin for Dotclear 2
 *
 * @package Dotclear
 * @subpackage Plugins
 *
 * @author Julien Wajsberg and contributors
 *
 * @copyright Julien Wajsberg and contributors
 * @copyright GPL-2.0 https://www.gnu.org/licenses/gpl-2.0.html
 */
declare(strict_types=1);

if (isset($this) && is_object($this) && method_exists($this, 'registerModule') && isset($this->id) && is_string($this->id)) {
    $this->registerModule(
        'Accessible Captcha',
        'This is an accessible captcha',
        'Julien Wajsberg',
        '7.0',
        [
            'date'        => '2026-11-08T10:07:30+0100',
            'requires'    => [['core', '2.40']],
            'permissions' => 'My',
            'priority'    => 200,
            'type'        => 'plugin',

            'details'    => 'https://open-time.net/?q=accessibleCaptcha',
            'support'    => 'https://github.com/franck-paul/accessibleCaptcha',
            'repository' => 'https://raw.githubusercontent.com/franck-paul/accessibleCaptcha/main/dcstore.xml',
            'license'    => 'gpl2',
        ]
    );
}
