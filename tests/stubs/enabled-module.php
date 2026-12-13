<?php
/**
 * Lets route-registration tests run without the CRM plugin.
 * Mirrors an enabled hvac row: is_module_enabled() reads this and does not write.
 */
namespace Service_OS_CRM\Services;

class Module_Service {
    public function get_by_slug($slug) {
        return (object) [
            'slug' => $slug,
            'is_enabled' => 1,
        ];
    }
}
