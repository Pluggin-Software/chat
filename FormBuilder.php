<?php
declare(strict_types=0);

namespace estuaries_modules\Chat;

use estuaries\Core;
use estuaries\Forms;

/**
 * core's form builders (estuaries\Forms) for the manage screens' role
 * pickers and person picker. Modules does not use the trait, and putting it
 * on Chat would make every Forms method a public method of the request
 * surface; this holds it, with the Core it reads.
 */
final class FormBuilder
{
    use Forms;

    public Core $core;
    public $db;
    public array $get = [];
    public array $post = [];
    public array $session = [];

    public function __construct(Core $core)
    {
        $this->core    = $core;
        $this->db      = $core->db;
        $this->session = (array) ($core->session ?? []);
    }
}
