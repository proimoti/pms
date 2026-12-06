<?php

namespace Tests\Feature\Screens;

/**
 * Първи списък с промени по екраните (05.12.2026), стъпка 2: менюто.
 *
 * - менюто показва само групите; при клик групата се разгъва (<details>);
 * - групата на отворената страница е разгъната, другите са свити;
 * - програмата помни кои групи са отворени, в браузъра (localStorage).
 */
class MenuGroupsTest extends ScreenTestCase
{
    private function menu(string $url): string
    {
        $html = $this->get($url)->assertOk()->getContent();
        $start = strpos($html, '<nav class="side"');
        $this->assertNotFalse($start, 'Няма меню.');

        return substr($html, $start, strpos($html, '</nav>', $start) - $start);
    }

    /** @return array<string, bool> група → разгъната ли е */
    private function menuGroups(string $menu): array
    {
        preg_match_all('#<details class="menu-group" data-group="([a-z]+)"( open)?>\s*<summary class="group">([^<]+)</summary>#u', $menu, $m, PREG_SET_ORDER);
        $groups = [];
        foreach ($m as $match) {
            $this->assertSame(__('registry.menu_groups.'.$match[1]), trim($match[3]));
            $groups[$match[1]] = $match[2] !== '';
        }

        return $groups;
    }

    public function test_every_group_is_a_foldable_block_with_its_pages_inside(): void
    {
        $this->actingAs($this->staff());
        $menu = $this->menu('/dashboard');

        $this->assertSame(array_keys(__('registry.menu_groups')), array_keys($this->menuGroups($menu)));
        // Страниците са вътре в групата си.
        foreach (['contracts' => ['/lease-contracts', '/owner-contracts'], 'registry' => ['/properties', '/brokers'], 'reports' => ['/reports/payouts']] as $group => $links) {
            $block = $this->block($menu, $group);
            foreach ($links as $link) {
                $this->assertStringContainsString('href="'.$link.'"', $block, "{$link} е в групата {$group}");
            }
        }
        $this->assertStringNotContainsString('href="/properties"', $this->block($menu, 'contracts'));
        // „Начало“ и долната част са извън групите.
        $this->assertStringContainsString('<a class="item" href="/dashboard"', $menu);
        $this->assertStringContainsString('class="side-foot"', $menu);
    }

    public function test_only_the_group_of_the_open_page_is_unfolded(): void
    {
        $this->actingAs($this->staff());

        $this->assertSame([], array_keys(array_filter($this->menuGroups($this->menu('/dashboard')))), 'на „Начало“ всички са свити');
        $this->assertSame(['registry'], array_keys(array_filter($this->menuGroups($this->menu('/properties')))));
        $this->assertSame(['contracts'], array_keys(array_filter($this->menuGroups($this->menu('/lease-contracts')))));
        $this->assertSame(['charges'], array_keys(array_filter($this->menuGroups($this->menu('/charges?month=2026-12')))));
        $this->assertSame(['reports'], array_keys(array_filter($this->menuGroups($this->menu('/reports/expired')))));
        // И в карта или форма вътре в раздела.
        $this->assertSame(['contracts'], array_keys(array_filter($this->menuGroups($this->menu('/owner-contracts/create')))));
    }

    public function test_open_groups_are_remembered_in_the_browser(): void
    {
        $this->actingAs($this->staff());
        $html = $this->get('/properties')->getContent();

        // При зареждане се отварят запомнените групи; при отваряне и затваряне списъкът се записва.
        $this->assertStringContainsString("const MENU_KEY = 'pms.menu.open';", $html);
        $this->assertStringContainsString('localStorage.getItem(MENU_KEY)', $html);
        $this->assertStringContainsString('localStorage.setItem(MENU_KEY', $html);
        $this->assertStringContainsString("addEventListener('toggle'", $html);
        // Запомненото е за един вход: записва се с белега на входа и важи само при същия белег.
        $this->assertStringContainsString('JSON.stringify({ login: menuLogin,', $html);
        $this->assertStringContainsString('saved.login === menuLogin', $html);
    }

    public function test_a_new_login_clears_the_remembered_groups(): void
    {
        $user = $this->staff();
        $this->actingAs($user)->withSession(['menu_login' => 'stariyvhod123456']);
        $this->assertStringContainsString('data-menu-login="stariyvhod123456"', $this->menu('/properties'));

        // Нов вход: нов белег, затова запомнените групи не важат; отворена е само групата на страницата.
        event(new \Illuminate\Auth\Events\Login('web', $user, false));
        $new = session('menu_login');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{16}$/', $new);
        $this->assertNotSame('stariyvhod123456', $new);
        $menu = $this->menu('/properties');
        $this->assertStringContainsString('data-menu-login="'.$new.'"', $menu);
        $this->assertSame(['registry'], array_keys(array_filter($this->menuGroups($menu))));

        // До изхода белегът е същият (изборът се помни).
        $this->assertStringContainsString('data-menu-login="'.$new.'"', $this->menu('/lease-contracts'));

        // Втори вход: пак нов белег.
        event(new \Illuminate\Auth\Events\Login('web', $user, false));
        $this->assertNotSame($new, session('menu_login'));
    }

    public function test_the_group_arrow_is_a_real_arrow(): void
    {
        $this->actingAs($this->staff());
        $html = $this->get('/dashboard')->getContent();

        // Свита група ▸, разгъната ▾ — самите знаци, не код.
        // Достатъчно голяма, за да се вижда (06.12.2026).
        $this->assertStringContainsString('nav.side summary.group::after { content: "▸"; font-size: 20px;', $html);
        $this->assertStringContainsString('nav.side details[open] > summary.group::after { content: "▾"; }', $html);
        // Никакви невидими управляващи знаци в страницата (те излизат като „□“).
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $html);
    }

    private function block(string $menu, string $group): string
    {
        $start = strpos($menu, 'data-group="'.$group.'"');
        $this->assertNotFalse($start, "Няма група {$group}.");

        return substr($menu, $start, strpos($menu, '</details>', $start) - $start);
    }
}
