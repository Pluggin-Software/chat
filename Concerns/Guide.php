<?php
declare(strict_types=0);

namespace estuaries_modules\Chat\Concerns;

use estuaries\Templater;

/**
 * The user guide (the module user-guide pattern, as DeskReservations and
 * Conference do it): assets/templates/guide-*.twig partials, joined here in
 * PHP rather than with {% include %}, which this framework's
 * single-template ArrayLoader cannot resolve (CLAUDE.md's Rendering
 * pipeline). Read on screen at /chat/m~/guide (Chat::rout_guide, reached
 * from the chat page's list-header ⋯ menu) and mailed in the welcome email
 * to whoever is granted [Chat] Admin or [Chat] Room Creator
 * (config.php's 'welcome' block, 'guide_method' => 'role_guide_html').
 * Both callers go through role_guide_html(), so the page and the email
 * never disagree.
 *
 * Part of the Chat class, split out of Chat.php by topic; it runs as Chat,
 * with all of its properties and collaborators.
 */
trait Guide
{
    /** Every section, in reading order. */
    public const GUIDE_FULL = ['chat', 'chat-admin'];

    /** The module roles that earn the admin section in a welcome email. */
    private const GUIDE_ADMIN_ROLES = ['[Chat] Admin', '[Chat] Room Creator'];

    /**
     * Render one or more guide sections, joined.
     *
     * @param array $parts one or more of GUIDE_FULL's names
     */
    public function guide_html(array $parts = self::GUIDE_FULL): string
    {
        // $this->links['index'] is the bare page url (Chat's own convention,
        // the same one manage_link() falls back to): "/chat", never
        // "/chat/m~". A route under the module marker — every manage screen
        // — is reached by appending "/m~/..." to it.
        $page = rtrim((string) ($this->links['index'] ?? '/chat'), '/');
        $vars = [
            // Links in email cannot be relative: a site-relative href
            // resolves against the mail client's own document, not the
            // site.
            'base_url'   => $this->core->full_base_web_url . $page,
            'manage_url' => $this->core->full_base_web_url . $page . '/m~',
        ];
        $html = '';

        foreach ($parts as $part) {
            if (!preg_match('/^[a-z-]+$/', (string) $part)) {
                continue;
            }

            $file = $this->module_path . '/assets/templates/guide-' . $part . '.twig';
            if (is_file($file)) {
                $html .= Templater::fill_template($file, null, $vars);
            }
        }

        return $html;
    }

    /**
     * The welcome email's guide, by the recipient's module role NAMES
     * (config.php's 'guide_takes_roles'): everyone gets the everyday
     * section; holding [Chat] Admin or [Chat] Room Creator adds the admin
     * one. No role names at all is a preview, and renders both — the same
     * convention DeskReservations and Conference use.
     */
    public function role_guide_html(array $role_names = []): string
    {
        if ($role_names === [] || array_intersect(self::GUIDE_ADMIN_ROLES, $role_names) !== []) {
            return $this->guide_html(self::GUIDE_FULL);
        }

        return $this->guide_html(['chat']);
    }

    /**
     * The user guide on screen. Chat::rout_guide decides which sections a
     * signed-in reader sees (Access::may_create_rooms(), which already
     * covers a chat admin, a Room Creator, an Admin and a Super User —
     * the same "core admins administer every module" rule everywhere else
     * in Chat) and hands them here.
     */
    private function guide_screen(array $parts): string
    {
        return Templater::fill_template($this->module_path . '/assets/templates/guide.twig', null, [
            'index_link' => (string) ($this->links['index'] ?? '/chat'),
            'guide'      => $this->guide_html($parts),
        ]);
    }
}
