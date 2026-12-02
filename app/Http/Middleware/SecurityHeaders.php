<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser protections on every response (fleet baseline, R-22 Priority 5.2; same shape as InfoDot's
 * middleware). A header the route already set is left alone.
 *
 * ENFORCED now: nosniff, X-Frame-Options SAMEORIGIN, a strict-origin-when-cross-origin referrer policy, a
 * Permissions-Policy that denies the powerful features this app never uses, and HSTS on secure requests only.
 * HSTS deliberately omits includeSubDomains and preload because sibling subdomains are not all on HTTPS-only.
 *
 * The Content-Security-Policy is REPORT-ONLY: the browser reports what it would have blocked to /csp-report and
 * blocks nothing, so the policy can be tightened from real traffic before anything is enforced. The origins listed
 * are the ones the pages really load (Google Fonts, the Tailwind Play CDN script on the app layout, the Unsplash
 * welcome photo, ui-avatars profile pictures). EA-8: enforced, with a per-response script nonce; the note that follows
 * predates it and is kept for history: 'unsafe-inline' and 'unsafe-eval' stayed on script-src then: the
 * layouts carry inline scripts, Livewire's bundled Alpine evaluates expressions with the Function constructor, and
 * the report log decides what can go.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // EA-8: one nonce per response, used by @vite, Livewire's script tags and the layout's own inline scripts.
        Vite::useCspNonce();

        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            // EA-8: enforced by default; SECURITY_CSP_ENFORCE=false drops back to report-only without a deploy.
            (config('security.csp_enforce', true) ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only') => $this->policy(),
        ];

        $hsts = (int) config('security.hsts_seconds', 0);

        if ($request->isSecure() && $hsts > 0) {
            $headers['Strict-Transport-Security'] = 'max-age='.$hsts;
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    private function policy(): string
    {
        return implode('; ', [
            "default-src 'self'",
            // cdn.tailwindcss.com: the Tailwind Play CDN script in layouts/app.blade.php.
            // No 'unsafe-inline' and no third-party script host: inline scripts carry the nonce. 'unsafe-eval' remains
            // because Livewire 3 ships Alpine's standard build, which evaluates x-data expressions (residual risk,
            // recorded in the EA report; Alpine's CSP build would remove it).
            "script-src 'self' 'nonce-".Vite::cspNonce()."' 'unsafe-eval'",
            // fonts.googleapis.com: IBM Plex Sans Condensed and Material Symbols.
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
            "font-src 'self' data: https://fonts.gstatic.com",
            // images.unsplash.com: the welcome photo. ui-avatars.com: Jetstream's default profile picture
            // (profile_photo_url) in the navigation menu.
            "img-src 'self' data: blob: https://images.unsplash.com https://ui-avatars.com",
            "connect-src 'self'",
            // InfoDot's origin: signing out posts here, then the browser is sent on to InfoDot's end-session page.
            "form-action 'self' ".rtrim((string) config('dotsso.issuer', 'https://infodot.co.za'), '/'),
            "frame-ancestors 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            'report-uri /csp-report',
        ]);
    }
}
