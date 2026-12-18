<?php

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

/**
 * The icon links in $html: each one's rel and the file it points to under public/.
 *
 * @return array<int, array{0: string, 1: string}>
 */
function faviconLinks(string $html): array
{
    preg_match_all('/<link rel="(icon|shortcut icon|apple-touch-icon|manifest)"[^>]*href="([^"]+)"/', $html, $links, PREG_SET_ORDER);

    return array_map(fn (array $link) => [$link[1], ltrim(parse_url(html_entity_decode($link[2]), PHP_URL_PATH), '/')], $links);
}

it('gives every page the icons from public/favicon, each a file that\'s there', function () {
    Role::findOrCreate('Admin');
    $user = User::factory()->create()->assignRole('Admin');

    $pages = [
        test()->get(route('login'))->assertOk()->getContent(),
        test()->get(route('password.set', ['token' => Password::broker('new_users')->createToken($user), 'email' => $user->email]))->getContent(),
        test()->actingAs($user)->get(route('admin.dashboard'))->assertOk()->getContent(),
    ];

    foreach ($pages as $html) {
        $links = faviconLinks($html);

        expect(array_column($links, 0))->toBe(['icon', 'icon', 'shortcut icon', 'apple-touch-icon', 'manifest']);

        foreach (array_column($links, 1) as $file) {
            expect($file)->toStartWith('favicon/')->and(public_path($file))->toBeFile();
        }
    }
});

it('names the app in its manifest, with icons that are there', function () {
    $manifest = json_decode(file_get_contents(public_path('favicon/site.webmanifest')), true);

    expect($manifest['name'])->toBe('RFQ Management System')
        ->and($manifest['icons'])->toHaveCount(2);

    foreach ($manifest['icons'] as $icon) {
        expect(public_path('favicon/'.$icon['src']))->toBeFile();
    }

    // Asked for at the root by browsers, and by pages without links.
    expect(filesize(public_path('favicon.ico')))->toBeGreaterThan(0);
});
