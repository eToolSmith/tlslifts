<?php
defined('AUTOUPDATER_LIB') or die;

class AutoUpdater_Upgrader_Skin_Compatibility
{
    const FEEDBACK_MESSAGE = 'Upgrader feedback: ';
}

class AutoUpdater_Upgrader_Skin_Plugin_Compatibility extends Plugin_Upgrader_Skin
{
    public function feedback($string_value, ...$args)
    {
        AutoUpdater_Log::debug(AutoUpdater_Upgrader_Skin_Compatibility::FEEDBACK_MESSAGE . $string_value);
        $this->feedback[] = $string_value;
    }
}

class AutoUpdater_Upgrader_Skin_Theme_Compatibility extends Theme_Upgrader_Skin
{
    public function feedback($string_value, ...$args)
    {
        AutoUpdater_Log::debug(AutoUpdater_Upgrader_Skin_Compatibility::FEEDBACK_MESSAGE . $string_value);
        $this->feedback[] = $string_value;
    }
}

class AutoUpdater_Upgrader_Skin_Languagepack_Compatibility extends Language_Pack_Upgrader_Skin
{
    public function feedback($string_value, ...$args)
    {
        AutoUpdater_Log::debug('Upgrader feedback: ' . $string_value);
        $this->feedback[] = $string_value;
    }
}
