<?php
defined('AUTOUPDATER_LIB') or die;

class AutoUpdater_Helper_Extension
{
    /**
     * @param string $slug
     *
     * @return bool
     */
    public static function isSlugTraversal($slug)
    {
        return (bool) preg_match('!(\A|/)\.\.(/|\Z)!', $slug);
    }

    /**
     * Find the plugin real case-sensitive slug
     * @param string $slug
     *
     * @return string|null
     */
    public static function getPluginRealSlug($slug)
    {
        $slug = strtolower($slug);
        $plugin_dir_paths = glob(WP_PLUGIN_DIR . '/*');
        $plugin_dirs = array();

        foreach ($plugin_dir_paths as $dir_path) {
            $dir = basename($dir_path);
            $plugin_dirs[] = $dir;

            // Single file plugin
            if (strpos($slug, '/') === false) {
                if (strtolower($dir) === $slug) {
                    return $dir; // It is file
                }
                continue;
            }

            // Plugin in directory
            if (strtolower($dir) === dirname($slug)) {
                $plugin_files = array();
                $plugin_file_paths = glob(WP_PLUGIN_DIR . '/' . $dir . '/*.php');

                // The same plugin main file as the input slug
                foreach ($plugin_file_paths as $file_path) {
                    $file = basename($file_path);
                    $plugin_files[] = $file;
                    $slug_file = basename($slug);
                    if (strtolower($file) === $slug_file) {
                        return $dir . '/' . $file;
                    }
                }

                // Plugin main file has changed
                foreach ($plugin_file_paths as $file_path) {
                    $data = get_file_data($file_path, array('Version' => 'Version'));
                    if (!empty($data['Version'])) {
                        return $dir . '/' . basename($file_path);
                    }
                }

                AutoUpdater_Log::error(sprintf("Plugin real file in directory: %s not found based on slug: %s\nList of plugin files: %s", $dir, $slug, implode(', ', $plugin_files)));
                return null;
            }
        }

        AutoUpdater_Log::error(sprintf("Plugin real directory not found based on slug: %s\nList of plugins directories: %s", $slug, implode(', ', $plugin_dirs)));
        return null;
    }

    /**
     * Find the theme real case-sensitive slug
     * @param string $slug
     *
     * @return string|null
     */
    public static function getThemeRealPath(&$slug)
    {
        // Theme in directory: wp-themes/slug
        $files = glob(WP_CONTENT_DIR . '/themes/*/style.css');
        foreach ($files as $file_path) {
            $slug_based_on_file = basename(dirname($file_path));
            // Is directory before style.css file the same as slug?
            if (strtolower($slug_based_on_file) === $slug) {
                $slug = $slug_based_on_file;
                return $file_path;
            }
        }

        // Theme in subdirectory: wp-themes/slug-1.0.0/slug
        $files = glob(WP_CONTENT_DIR . '/themes/*/*/style.css');
        foreach ($files as $file_path) {
            $slug_based_on_file = basename(dirname($file_path));
            // Is directory before style.css file the same as slug?
            if (strtolower($slug_based_on_file) === $slug) {
                $slug = $slug_based_on_file;
                return $file_path;
            }
        }

        return null;
    }

    /**
     * Validate that the slug is an Elementor slug and that Elementor core is active.
     *
     * @param string $slug
     * @return array|null Null if valid, or an early-exit response array
     */
    public static function validateElementorSlug($slug)
    {
        if (substr($slug, -4) !== '.php') {
            $slug .= '.php';
        }

        if ($slug !== 'elementor-pro/elementor-pro.php' && $slug !== 'elementor/elementor.php') {
            return array(
                'success' => true,
                'message' => 'Slug does not match either Elementor or Elementor Pro.',
            );
        }

        if (!is_plugin_active('elementor/elementor.php')) {
            return array(
                'success' => true,
                'message' => 'Elementor plugin is not active, skipping task.',
            );
        }

        return null;
    }

    public static function loadMasterSliderPro()
    {
        if (
            file_exists(WP_PLUGIN_DIR . '/masterslider/includes/init/define.php')
            && file_exists(WP_PLUGIN_DIR . '/masterslider/public/class-master-slider.php')
            && file_exists(WP_PLUGIN_DIR . '/masterslider/admin/class-master-slider-admin.php')
        ) {
            include_once WP_PLUGIN_DIR . '/masterslider/includes/init/define.php';
            include_once WP_PLUGIN_DIR . '/masterslider/public/class-master-slider.php';
            include_once WP_PLUGIN_DIR . '/masterslider/admin/class-master-slider-admin.php';
        }
    }
}
