<?php

namespace Tests\Feature\Screens;

use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\Owner;
use App\Models\Tenant;
use App\Support\Mask;
use Illuminate\Support\Facades\DB;

/**
 * Телефонът и имейлът на наемателите и собствениците не се пазят открито в
 * журнала и в записа на писмата (PROJECT.md, т. 8, 01.12.2026): там е само
 * скрит вид (например iv***@abv.bg). Само измислени данни.
 */
class ContactsInLogsTest extends ScreenTestCase
{
    private function auditJson(): string
    {
        return DB::table('audit_log')->pluck('changes')->implode("\n");
    }

    public function test_mask_shows_only_a_hint(): void
    {
        $this->assertSame('iv***@abv.bg', Mask::email('ivan.petrov@abv.bg'));
        $this->assertSame('i***@abv.bg', Mask::email('iv@abv.bg'));
        $this->assertSame('***', Mask::email('не е имейл'));
        $this->assertSame('***301', Mask::phone('0888 300 301'));
        $this->assertSame('***', Mask::phone('112'));
        $this->assertNull(Mask::email(null));
        $this->assertNull(Mask::phone(''));
    }

    public function test_audit_log_has_masked_phone_and_email_when_created_and_changed(): void
    {
        $this->actingAs($this->staff());

        foreach (['tenants' => Tenant::class, 'owners' => Owner::class] as $section => $class) {
            $this->post("/{$section}", ['name' => 'Иван Измислен', 'phone' => '0888 111 222', 'email' => 'ivan.izmislen@example.test'])->assertSessionHasNoErrors();
            $party = $class::query()->sole();
            $this->put("/{$section}/{$party->id}", ['number' => $party->number, 'name' => 'Иван Измислен', 'phone' => '0888 333 444', 'email' => 'novo.ime@example.test'])
                ->assertSessionHasNoErrors();

            $created = AuditLog::query()->where('auditable_type', $section)->where('auditable_id', $party->id)->where('event', 'created')->sole()->changes;
            $this->assertSame(['old' => null, 'new' => '***222'], $created['phone']);
            $this->assertSame(['old' => null, 'new' => 'iv***@example.test'], $created['email']);

            $updated = AuditLog::query()->where('auditable_type', $section)->where('auditable_id', $party->id)->where('event', 'updated')->sole()->changes;
            $this->assertSame(['old' => '***222', 'new' => '***444'], $updated['phone']);
            $this->assertSame(['old' => 'iv***@example.test', 'new' => 'no***@example.test'], $updated['email']);
        }

        $json = $this->auditJson();
        foreach (['0888 111 222', '0888 333 444', 'ivan.izmislen@example.test', 'novo.ime@example.test', '111 222'] as $raw) {
            $this->assertStringNotContainsString($raw, $json);
        }
    }

    public function test_email_log_keeps_only_masked_addresses(): void
    {
        $this->actingAs($this->staff());
        $entry = EmailLog::record(['kind' => 'statement', 'intended_to' => 'boris.izmislen@example.test', 'delivered_to' => 'office-test@example.test',
            'mode' => 'redirect', 'status' => EmailLog::SENT]);

        $this->assertSame(['bo***@example.test', 'of***@example.test'], [$entry->intended_to, $entry->delivered_to]);
        $row = (array) DB::table('email_log')->where('id', $entry->id)->first();
        $this->assertSame(['bo***@example.test', 'of***@example.test'], [$row['intended_to'], $row['delivered_to']]);
        $this->assertStringNotContainsString('boris.izmislen', json_encode(DB::table('email_log')->get()));
    }

    public function test_portal_invitation_does_not_put_the_email_in_the_audit_log(): void
    {
        $tenant = $this->record(Tenant::class, ['name' => 'Мила Измислена', 'email' => 'mila.izmislena@example.test']);
        $this->actingAs($this->staff(['is_company_admin' => true]));

        $this->post("/tenants/{$tenant->id}/portal/invite")->assertRedirect("/tenants/{$tenant->id}");

        $this->assertStringNotContainsString('mila.izmislena@example.test', $this->auditJson());
        $this->assertStringContainsString('mi***@example.test', $this->auditJson());
        $this->assertStringNotContainsString('mila.izmislena', json_encode(DB::table('email_log')->get()));
    }
}
