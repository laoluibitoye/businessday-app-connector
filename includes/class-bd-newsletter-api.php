<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Newsletter signup — bridges the theme's existing FluentCRM connection
 * (addons/newsletter-fluentcrm/includes/client.php) rather than reimplementing it. Reuses
 * bday_newsletter_get_lists() for listing and calls the same remote fc-bridge/v1/subscribe
 * endpoint the website's own AJAX handler (includes/shortcode.php) calls, so a subscribe from
 * the app lands in the exact same FluentCRM lists as one from the website.
 */
class BD_Newsletter_Api
{
    private static ?self $instance = null;
    const NAMESPACE = 'businessday-app/v1';
    const TTL = 300;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
            add_action('rest_api_init', [self::$instance, 'registerRoutes']);
        }
        return self::$instance;
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::NAMESPACE, '/newsletters', [
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => [$this, 'handleList'],
        ]);

        register_rest_route(self::NAMESPACE, '/newsletters/subscribe', [
            'methods' => 'POST',
            'permission_callback' => '__return_true',
            'callback' => [$this, 'handleSubscribe'],
            'args' => [
                'email' => ['required' => true],
                'lists' => ['required' => false],
                'detach_lists' => ['required' => false],
            ],
        ]);
    }

    public function handleList(): WP_REST_Response
    {
        if (!function_exists('bday_newsletter_get_lists')) {
            return new WP_REST_Response(['lists' => []], 200);
        }

        $cacheKey = 'newsletter_lists';
        $cached = BD_App_Cache::get($cacheKey);
        if ($cached === false) {
            $lists = bday_newsletter_get_lists();
            $descriptions = function_exists('bday_newsletter_setting')
                ? (array) bday_newsletter_setting('list_descriptions', [])
                : [];
            $visible = self::visibleListIds();

            $items = [];
            foreach ($lists as $list) {
                $id = (string) ($list['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                // Same rule as the website: only lists ticked under "Visible lists". The theme stores
                // those IDs as integers; this used to compare them strictly against the string $id,
                // which never matched, so the app got an empty list whenever any list was ticked.
                if (!in_array((int) $id, $visible, true)) {
                    continue;
                }
                $items[] = [
                    'id' => $id,
                    'title' => (string) ($list['title'] ?? $list['name'] ?? 'Newsletter'),
                    'description' => (string) ($descriptions[$id] ?? ''),
                ];
            }

            $cached = ['lists' => $items];
            BD_App_Cache::set($cacheKey, $cached, self::TTL);
        }

        $response = new WP_REST_Response($cached, 200);
        BD_App_Cache::applyPublicCacheHeaders($response, self::TTL);
        return $response;
    }

    /** @return int[] The theme's "Visible lists" setting. */
    private static function visibleListIds(): array
    {
        return function_exists('bday_newsletter_setting')
            ? array_map('intval', (array) bday_newsletter_setting('visible_lists', []))
            : [];
    }

    /**
     * Soft throttle in transients. Same limits as the website's signup handler: a loose per-IP
     * ceiling (REMOTE_ADDR may be a shared Cloudflare edge address) and a tight per-email limit.
     */
    private static function rateLimited(string $bucket, int $max, int $window): bool
    {
        $key = 'bd_app_nl_rl_' . md5($bucket);
        $count = (int) get_transient($key);
        if ($count >= $max) {
            return true;
        }
        set_transient($key, $count + 1, $window);
        return false;
    }

    /**
     * Add-only. Each call adds the email to the visible lists it names and never removes it from
     * any list.
     *
     * `detach_lists` is still accepted, so app builds that send it keep working, but it is
     * ignored. The app starts with every list ticked and sends each unticked one as a detach, for
     * whatever email was typed. So a reader signing up for one newsletter was removed from all
     * the others, and anyone could take any address off every list. Lists not ticked under
     * "Visible lists" are dropped too; this route used to pass any list ID through, internal
     * lists included. Unsubscribing belongs to the signed-in account flow and to the unsubscribe
     * link in FluentCRM's own emails.
     */
    public function handleSubscribe(WP_REST_Request $request): WP_REST_Response
    {
        if (!function_exists('bday_newsletter_api_request')) {
            return new WP_REST_Response(['message' => 'Newsletter signup is not configured.'], 503);
        }

        if (self::rateLimited('ip:' . (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 30, MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['message' => 'Too many attempts. Please wait a moment and try again.'], 429);
        }

        $email = sanitize_email((string) $request->get_param('email'));
        if (!is_email($email)) {
            return new WP_REST_Response(['message' => 'Enter a valid email address.'], 400);
        }

        if (self::rateLimited('email:' . strtolower($email), 5, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['message' => 'Too many attempts. Please wait a few minutes and try again.'], 429);
        }

        $requested = array_map('intval', (array) $request->get_param('lists'));
        $lists = array_values(array_intersect(self::visibleListIds(), $requested));
        if (empty($lists)) {
            return new WP_REST_Response(['message' => 'Choose at least one newsletter.'], 400);
        }

        $firstName = sanitize_text_field((string) $request->get_param('firstName'));

        $result = bday_newsletter_api_request('subscribe', 'POST', [
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => '',
            'lists' => $lists,
            'detach_lists' => [],
        ]);

        if (is_wp_error($result)) {
            return new WP_REST_Response(['message' => 'Could not complete signup. Please try again.'], 502);
        }

        return new WP_REST_Response(['subscribed' => true], 200);
    }
}
