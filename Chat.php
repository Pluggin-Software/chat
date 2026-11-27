<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\Modules;
use estuaries\ModulesInterface;

/**
 * Chat: rooms, direct messages and small groups for any Estuaries site —
 * search, attachments, reactions and threads, with message text sealed with
 * the server's secrets.key. This is the scaffold (core 2.101.0 plan, task 2):
 * the tables, config and test harness every later task builds on. Routes,
 * writes and templates land in the tasks that follow.
 */
class Chat extends Modules implements ModulesInterface
{
    /** No request reaches anything here yet; later tasks add their names. */
    public const REQUEST_METHODS = [];

    function __construct(Core $core, $get = [], $post = [], $session = [], $module_name = __CLASS__, $attachment_id = null, $alternate_url_up_to_module = null, $module_page_vars = null)
    {
        parent::__construct($core, $get, $post, $session, $module_name, $attachment_id, $alternate_url_up_to_module, $module_page_vars);

        $this->module_links(__CLASS__);
        $this->base_url  = $this->url_up_to_module;
        $this->url_array = $this->core->module_url_array;

        $this->loader();
    }

    public function process($get = [], $post = [])
    {
        return '';
    }

    public function add($get = [], $post = [])
    {
        return '';
    }

    public function edit($id, $get = [], $post = [])
    {
        return '';
    }

    public function delete($id, $get = [], $post = [])
    {
        return '';
    }

    public function form_prep(array $vars_array)
    {
        return '';
    }

    /** The module's home page. Built in a later task. */
    public function rout_index()
    {
        return '';
    }

    /**
     * config.php's declared daily cron job (Cron::declared() resolves the
     * class and method named there against the real tree — CronRegistryTest
     * asserts no declared job is broken). Retention lands in a later task.
     */
    public function cron_retention(): string
    {
        return '';
    }
}
