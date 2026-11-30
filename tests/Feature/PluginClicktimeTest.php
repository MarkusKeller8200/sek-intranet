<?php

namespace Tests\Feature;

use App\Auth\IntranetUser;
use App\Data\Contracts\DocumentRepository;
use App\Data\Contracts\UserRepository;
use App\Data\Store\JsonStore;
use App\Plugins\PersonalDataUnlock;
use App\Plugins\PluginManager;
use App\Support\PersonLinks;
use App\Support\RolePins;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Zeiterfassung\Buchungsarten;
use Modules\Zeiterfassung\Data\Contracts\EintragRepository;
use Modules\Zeiterfassung\Data\Contracts\MonatRepository;
use Modules\Zeiterfassung\Sollzeiten;
use Modules\Zeiterfassung\Vorgesetzte;
use Plugins\Clicktime\Importer;
use Plugins\Clicktime\Months;
use Plugins\Clicktime\Plugin;
use RuntimeException;
use Tests\TestCase;

/**
 * ClickTime (#29, #30): Manifest aus der OpenAPI-Beschreibung, Demo-Modus, Anmeldung, Filter, Sperre der
 * Personendaten ausserhalb der Schweiz, Abgleich. Alle Antworten sind erfunden.
 */
class PluginClicktimeTest extends TestCase
{
    private const TOKEN_URL = 'https://login.clicktime.ch/auth/realms/openapi/protocol/openid-connect/token';

    private const API = 'https://login2.clicktime.ch/api/v3/customers/12345';

    /**
     * @param  array<string, mixed>  $settings
     */
    private function enable(array $settings, bool $allowWrite = false): void
    {
        $manager = app(PluginManager::class);
        $manager->saveSettings('clicktime', $settings + ['_allow_write' => $allowWrite]);
        $manager->setEnabled('clicktime', true);
    }

    private function realAccount(bool $swiss = true, bool $endtest = false): void
    {
        config(['intranet.server_in_switzerland' => $swiss]);
        $this->enable(['demo' => false, 'endtest' => $endtest, 'customer' => '12345', 'client_id' => 'intranet-client-1', 'client_secret' => 'geheimes-secret-987']);
    }

    public function test_manifest_with_all_endpoints_and_examples(): void
    {
        $manifest = app(PluginManager::class)->manifest('clicktime');
        $this->assertCount(52, $manifest->endpoints(), '51 Endpunkte aus der OpenAPI-Beschreibung von ClickTime und /approvals (#200)');
        $this->assertSame('oauth2_client_credentials', $manifest->auth()['type']);
        $this->assertEqualsCanonicalizing(['client_id', 'client_secret'], $manifest->secretKeys());

        foreach ($manifest->endpoints() as $endpoint) {
            foreach ($endpoint['params'] ?? [] as $param) {
                $this->assertTrue(isset($param['default']) || isset($param['example']), "{$endpoint['id']}: {$param['name']} ohne Beispiel");
            }
            if (in_array($endpoint['method'], ['POST', 'PUT', 'PATCH'], true)) {
                $this->assertArrayHasKey('body', $endpoint, "{$endpoint['id']}: Beispiel-Body fehlt");
            }
            $this->assertStringNotContainsString('example.com', (string) json_encode($endpoint), "{$endpoint['id']}: Beispiel aus der Doku nicht ersetzt");
        }
        $this->assertTrue($manifest->endpoint('entries')['personal_data'] ?? false);
        $this->assertArrayNotHasKey('personal_data', $manifest->endpoint('departments'));
    }

    public function test_demo_mode_answers_without_requests(): void
    {
        Http::fake();
        $this->enable(['demo' => true]);
        $this->signInAs('admin');

        $this->postJson('/plugins/clicktime/test')->assertOk()->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'Demo-Modus: 4 Abteilungen.');
        $this->postJson('/plugins/clicktime/aktion/employees', ['options' => []])->assertOk()
            ->assertJsonPath('rows.0.name', 'Andrea Muster')
            ->assertJsonPath('rows.0.department', 'Schulverwaltung')
            ->assertJsonPath('rows.2.managers', 'Beat Beispiel');
        $this->postJson('/plugins/clicktime/aktion/lookup', ['options' => ['email' => 'daniel.probe@sekbuelach.example']])->assertOk()
            ->assertJsonPath('rows.0.value', '3')
            ->assertJsonPath('rows.4.value', 'Beat Beispiel');

        // Buchungen: Filter wirken, am 3. Arbeitstag fehlt ein Eintrag
        $ctx = app(PluginManager::class)->context('clicktime', null);
        $entries = (array) $ctx->call('entries', ['filters' => 'day::GE::2026-10-01|day::LE::2026-10-31|employee_no::IN::3'])->json();
        $this->assertSame([3], array_values(array_unique(array_column($entries, 'employee_no'))));
        $this->assertNotContains('2026-10-05', array_column($entries, 'day'));
        $this->assertContains('2026-10-06', array_column($entries, 'day'));
        Http::assertNothingSent();
    }

    public function test_real_account_sends_token_and_repeated_filters(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-abc-123456', 'expires_in' => 3600]),
            self::API.'/departments' => Http::response([['number' => '10', 'name' => 'Schulleitung']]),
            self::API.'/entries*' => Http::response([]),
        ]);
        $this->realAccount();
        $this->signInAs('admin');

        $this->postJson('/plugins/clicktime/test')->assertOk()->assertJsonPath('message', 'Verbunden mit ClickTime: 1 Abteilungen.');
        app(PluginManager::class)->context('clicktime', null)->call('entries', ['filters' => ['day::GE::2026-10-01', 'day::LE::2026-10-31']]);

        Http::assertSent(fn (Request $r): bool => $r->url() === self::TOKEN_URL && $r['grant_type'] === 'client_credentials' && $r['client_id'] === 'intranet-client-1');
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/entries?filters=day%3A%3AGE%3A%3A2026-10-01&filters=day%3A%3ALE%3A%3A2026-10-31')
            && $r->hasHeader('Authorization', 'Bearer token-abc-123456'));
    }

    public function test_outside_switzerland_endtest_only_without_personal_data(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-abc-123456', 'expires_in' => 3600]),
            self::API.'/*' => Http::response([['number' => '10', 'name' => 'Schulleitung']]),
        ]);

        // ohne Endtest: Demo-Modus erzwungen
        $this->realAccount(swiss: false);
        $this->assertTrue((new Plugin)->demoActive(app(PluginManager::class)->context('clicktime', null)));

        // mit Endtest: Abteilungen echt, Mitarbeitende gesperrt
        $this->realAccount(swiss: false, endtest: true);
        $ctx = app(PluginManager::class)->context('clicktime', null);
        $this->assertSame(200, $ctx->call('departments')->status());
        try {
            $ctx->call('employees');
            $this->fail('Personendaten dürfen nicht abgefragt werden.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Schweizer Server', $e->getMessage());
        }
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/employees'));
    }

    public function test_match_links_by_email_and_creates_nothing(): void
    {
        Http::fake();
        $this->enable(['demo' => true], allowWrite: true);
        $this->signInAs('admin');
        $before = count(app(UserRepository::class)->all());

        $preview = $this->postJson('/plugins/clicktime/aktion/match', ['options' => []])->assertOk()->json('rows');
        $status = array_column($preview, 'status', 'no');
        $this->assertSame('zuordnen', $status['1']);
        $this->assertSame('ohne Treffer', $status['5']);

        $this->postJson('/plugins/clicktime/aktion/match', ['options' => [], 'apply' => true, 'selected' => ['1', '2', '5']])->assertOk()
            ->assertJsonPath('message', '2 Personen mit ClickTime verknüpft (Datenherkunft). Angelegt oder gelöscht wurde nichts.');

        $links = app(PersonLinks::class);
        $andrea = collect(app(UserRepository::class)->all())->firstWhere('email', 'andrea.muster@sekbuelach.example');
        $this->assertSame((string) $andrea['id'], $links->findPerson('clicktime', '1'));
        $this->assertNull($links->findPerson('clicktime', '5'));
        $this->assertCount($before, app(UserRepository::class)->all(), 'niemand angelegt');

        $again = array_column($this->postJson('/plugins/clicktime/aktion/match', ['options' => []])->json('rows'), 'status', 'no');
        $this->assertSame('zugeordnet', $again['1']);
        $this->assertSame('zuordnen', $again['3']);
    }

    public function test_person_mapping_shows_linked_people_first(): void
    {
        Http::fake();
        $this->enable(['demo' => true]);
        $this->signInAs('admin');
        $links = app(PersonLinks::class);
        $andrea = collect(app(UserRepository::class)->all())->firstWhere('email', 'andrea.muster@sekbuelach.example');
        $links->recordSync((string) $andrea['id'], 'clicktime', 'source', '1');
        $beat = collect(app(UserRepository::class)->all())->firstWhere('email', 'beat.beispiel@sekbuelach.example');
        $links->recordSync((string) $beat['id'], 'clicktime', 'source', '999');

        // Beim Öffnen: nur Personen mit Zuordnung, mit Name und ID auf beiden Seiten (#202)
        $rows = $this->postJson('/plugins/clicktime/aktion/person-mapping', ['options' => ['all' => false]])->assertOk()
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'Zuordnungen') && str_contains($m, 'Alle anzeigen'))->json('rows');
        $byNo = collect($rows)->keyBy('no');
        $this->assertTrue($byNo->has('1') && $byNo->has('999'));
        $this->assertFalse(collect($rows)->contains(fn (array $r): bool => in_array($r['status'], ['ohne Intranet-Person', 'ohne ClickTime'], true)), 'gefiltert');
        $this->assertSame(['Andrea Muster', (string) $andrea['id'], 'Andrea Muster', 'zugeordnet'], [$byNo['1']['person'], $byNo['1']['person_id'], $byNo['1']['employee'], $byNo['1']['status']]);
        $this->assertSame('in ClickTime nicht gefunden', $byNo['999']['status']);

        // Alle anzeigen: auch ClickTime ohne Intranet-Person und Personal ohne ClickTime
        $alle = collect($this->postJson('/plugins/clicktime/aktion/person-mapping', ['options' => ['all' => true]])->assertOk()->json('rows'));
        $this->assertSame('ohne Intranet-Person', $alle->firstWhere('no', '5')['status']);
        $this->assertTrue($alle->contains('status', 'ohne ClickTime'));
        $this->assertFalse($alle->contains(fn (array $r): bool => $r['status'] === 'ohne ClickTime' && $r['person_id'] === (string) $andrea['id']));
    }

    public function test_filters_helper(): void
    {
        $this->assertSame(
            ['day' => ['GE', '2026-10-01'], 'day:LE' => ['LE', '2026-10-31'], 'employee_no' => ['IN', '1,2']],
            Plugin::filters('day::GE::2026-10-01|day::LE::2026-10-31|employee_no::IN::1,2'),
        );
    }

    public function test_target_time_per_day_from_cumulatives(): void
    {
        Http::fake();
        $this->enable(['demo' => true]);
        $this->signInAs('admin');

        // eine Abfrage je Tag (valid_from = valid_to), Sollzeit = Buchungsart 0; Kontrolle gegen den Monat
        $res = $this->postJson('/plugins/clicktime/aktion/targets', ['options' => ['month' => '2026-10', 'person' => '3']])->assertOk();
        $rows = $res->json('rows');
        $this->assertCount(31, $rows);
        $this->assertSame(['no' => '3', 'name' => 'Daniel Probe', 'weekday' => 'DO', 'day' => '01.10.', 'target' => '06:43', 'hours' => '6.72', 'note' => ''], $rows[0]);
        $this->assertSame(['SA', '00:00'], [$rows[2]['weekday'], $rows[2]['target']]);
        $this->assertStringContainsString('31 Abfragen', (string) $res->json('message'));
        $this->assertStringContainsString('Summe Tage 147:50, Monat 147:50 ✓', (string) $res->json('message'));
    }

    public function test_balances_and_month_sheet_with_gaps_and_pdf(): void
    {
        Http::fake();
        Storage::fake('local');
        $this->enable(['demo' => true]);
        $this->signInAs('admin');

        $this->postJson('/plugins/clicktime/aktion/balances', ['options' => ['date' => '2026-10-31', 'person' => '1']])->assertOk()
            ->assertJsonPath('rows.0.balance', 'Gleitzeit')
            ->assertJsonPath('rows.1.value', '15.50 d');

        // eine Person: Tage mit Lücke (3. Arbeitstag = Mo 05.10.2026) und Summen
        $one = $this->postJson('/plugins/clicktime/aktion/month', ['options' => ['month' => '2026-10', 'person' => 'daniel.probe@sekbuelach.example']])->assertOk();
        $this->assertStringContainsString('1 Arbeitstage ohne Buchung', (string) $one->json('message'));
        $this->assertContains(['day' => '05.10.2026', 'time' => '', 'hours' => '', 'type' => '', 'approval' => '', 'note' => 'keine Buchung'], $one->json('rows'));
        $this->assertSame('Arbeitszeit', $one->json('rows.0.type'));
        // Genehmigung aus /approvals (#200, #228; Demo: erste Monatshälfte, Daniel zweistufig – bis 10. beide Stufen,
        // 2. Stufe durch Nr. 1 zwei Tage später, danach nur Stufe 1 durch Nr. 2 am Folgetag)
        $this->assertSame('Genehmigt – Andrea Muster, 03.10.2026', $one->json('rows.0.approval'));
        $this->assertSame('Teilweise genehmigt (Stufe 1 von 2) – Beat Beispiel, 13.10.2026', collect($one->json('rows'))->firstWhere('day', '12.10.2026')['approval']);
        $this->assertSame('Offen', collect($one->json('rows'))->firstWhere('day', '20.10.2026')['approval']);

        // alle: Übersicht, PDF je Person nur einmal abgelegt
        $all = $this->postJson('/plugins/clicktime/aktion/month', ['options' => ['month' => '2026-10', 'pdf' => true]])->assertOk();
        $this->assertCount(5, $all->json('rows'));
        // Kumulative im Aufbau der echten Antwort (cumulative_values, Sollzeit = Nummer 0, sonst Name)
        $this->assertSame('184.80', $all->json('rows.0.target'));
        // Andrea: 21 Buchungen, 10 genehmigt, die Genehmigung vom 15.10. zurückgenommen; Daniel: 6 ganz, 4 erst Stufe 1
        $this->assertSame(['9 / 21', '6 / 21 (4 teilweise)', '0 / 0'], [$all->json('rows.0.approved'), $all->json('rows.2.approved'), $all->json('rows.3.approved')]);
        $this->assertStringContainsString('Ferien 8.40 h', (string) $one->json('message'));
        $this->assertStringContainsString('5 Monatsblätter', (string) $all->json('message'));
        $doc = collect(app(DocumentRepository::class)->all())->firstWhere('source', 'clicktime:monatsblatt:2026-10:3');
        $this->assertSame('monatsblaetter', $doc['category']);
        $this->assertSame('manage-signatures', $doc['ability']);
        $this->assertStringStartsWith('%PDF', (string) Storage::disk('local')->get((string) $doc['file_path']));
        $this->postJson('/plugins/clicktime/aktion/month', ['options' => ['month' => '2026-10', 'pdf' => true]])->assertOk();
        $this->assertCount(5, collect(app(DocumentRepository::class)->all())->filter(fn (array $d): bool => str_starts_with((string) ($d['source'] ?? ''), 'clicktime:monatsblatt:')));

        $this->postJson('/plugins/clicktime/aktion/month', ['options' => ['month' => '10.2026']])->assertJsonPath('status', 'error');
        Http::assertNothingSent();
    }

    public function test_changes_after_month_closing(): void
    {
        Http::fake();
        Storage::fake('local');
        $this->enable(['demo' => true]);
        $this->signInAs('admin');

        $this->postJson('/plugins/clicktime/aktion/changes', ['options' => ['month' => '2026-10']])->assertOk()
            ->assertJsonPath('status', 'warning');
        $this->postJson('/plugins/clicktime/aktion/close', ['options' => ['month' => '2026-10']])->assertOk()
            ->assertJsonPath('rows.0.entries', '21');
        Storage::disk('local')->assertExists('plugins/clicktime/abschluss/2026-10.json');

        // Demo simuliert nach dem Abschluss eine Korrektur bei Person 1
        $result = $this->postJson('/plugins/clicktime/aktion/changes', ['options' => ['month' => '2026-10', 'notify' => true]])->assertOk();
        $this->assertStringContainsString('1 neu, 1 geändert, 1 gelöscht', (string) $result->json('message'));
        $changes = array_column($result->json('rows'), 'change', 'day');
        $this->assertSame('geändert', $changes['01.10.2026']);
        $this->assertSame('neu', $changes['05.10.2026']);
        $this->assertSame('gelöscht', $changes['30.10.2026']);
        $this->assertContains('8.40 h 07:30–16:24 (Arbeitszeit)', array_column($result->json('rows'), 'before'));
        $this->assertGreaterThan(0, count(app(JsonStore::class)->all('notifications')));

        // erneuter Abschluss: keine Änderungen mehr
        $this->postJson('/plugins/clicktime/aktion/close', ['options' => ['month' => '2026-10']])->assertOk();
        $this->postJson('/plugins/clicktime/aktion/changes', ['options' => ['month' => '2026-10']])->assertOk()
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'keine Änderungen'));
    }

    public function test_diff_detects_new_changed_deleted(): void
    {
        $a = ['number' => '1', 'day' => '2026-10-01', 'time_from' => '07:30', 'time_to' => '12:00', 'hours' => 4.5, 'type' => '1000', 'activity' => ''];
        $b = ['number' => '2', 'day' => '2026-10-02'] + $a;
        $changed = ['hours' => 5.0] + $a;
        $new = ['number' => '3', 'day' => '2026-10-03'] + $a;
        $diff = Months::diff(['1' => ['1' => $a, '2' => $b]], ['1' => ['1' => $changed, '3' => $new]]);
        $this->assertSame(['geändert', 'gelöscht', 'neu'], array_column($diff, 'change'));
    }

    public function test_personal_data_unlocked_for_test_with_admin_pin(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-abc-123456', 'expires_in' => 3600]),
            self::API.'/*' => Http::response([['employee_no' => 1, 'first_name' => 'Andrea', 'last_name' => 'Muster']]),
        ]);
        app(RolePins::class)->set('admin', '24681357', null);
        $this->realAccount(swiss: false, endtest: true);
        $ctx = fn () => app(PluginManager::class)->context('clicktime', null);

        // nur die Administration; falscher PIN wird abgewiesen
        $this->signInAs('ict');
        $this->post('/plugins/clicktime/personendaten', ['pin' => '24681357'])->assertForbidden();
        $this->signInAs('admin');
        $this->get('/plugins/clicktime')->assertInertia(fn (Assert $page) => $page
            ->where('personalData.until', null)->where('personalData.canUnlock', true)->where('personalData.endpoints', 39));
        $this->post('/plugins/clicktime/personendaten', ['pin' => '11112222'])->assertSessionHasErrors('pin');
        $this->assertFalse(app(PersonalDataUnlock::class)->active('clicktime'));

        // richtiger PIN: befristet freigeschaltet, Aufruf geht an ClickTime, im Änderungsverlauf festgehalten
        $this->post('/plugins/clicktime/personendaten', ['pin' => '24681357'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(200, $ctx()->call('employees')->status());
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/employees'));
        $this->assertNotNull(collect(app(JsonStore::class)->all('audit_log'))->firstWhere('source', 'Plugin: Personendaten für Test freigeschaltet'));
        $this->assertStringNotContainsString('24681357', (string) json_encode(app(JsonStore::class)->all('audit_log')));

        // nach Ablauf bzw. Sperren wieder gesperrt
        $this->travel(61)->minutes();
        $this->assertFalse(app(PersonalDataUnlock::class)->active('clicktime'));
        $this->travelBack();
        $this->post('/plugins/clicktime/personendaten', ['pin' => '24681357']);
        $this->delete('/plugins/clicktime/personendaten')->assertRedirect();
        $this->expectException(RuntimeException::class);
        $ctx()->call('employees');
    }

    public function test_entries_in_real_format(): void
    {
        // Aufbau wie die echte Antwort (05.11.2026), erfundene Werte: Nummer leer, Name mehrsprachig, Pause negativ,
        // gelöschte Buchungen in der Liste
        $rows = [
            ['number' => 1, 'employee_no' => 9, 'day' => '2026-10-01', 'time_from' => '07:35:00', 'time_to' => '18:18:00', 'hours' => 10.716666666666667,
                'entry_type_number' => null, 'entry_type_name' => ['de' => 'Arbeitszeit', 'en' => 'Working hours'], 'entry_type_type' => 'WORK', 'deleted' => false],
            ['number' => 2, 'employee_no' => 9, 'day' => '2026-10-01', 'time_from' => null, 'time_to' => null, 'hours' => -0.5,
                'entry_type_number' => null, 'entry_type_name' => ['de' => 'Pause'], 'entry_type_short' => 'PP', 'entry_type_type' => 'WORK', 'deleted' => false],
            ['number' => 3, 'employee_no' => 9, 'day' => '2026-10-02', 'time_from' => null, 'time_to' => null, 'hours' => 8.4,
                'entry_type_number' => null, 'entry_type_name' => ['de' => 'Ferien', 'en' => 'Holidays'], 'entry_type_type' => 'HOLIDAYS', 'deleted' => true],
        ];
        $a = Months::normalize($rows[0]);
        $this->assertSame(['1', '2026-10-01', '07:35', '18:18', 10.72, 'Arbeitszeit', 'Arbeitszeit', 'WORK'], [$a['number'], $a['day'], $a['time_from'], $a['time_to'], $a['hours'], $a['type'], $a['type_name'], $a['category']]);
        $this->assertSame(-0.5, Months::normalize($rows[1])['hours']);
        $this->assertSame('-0.50 h (Pause)', Months::describe(Months::normalize($rows[1])));

        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-abc-123456', 'expires_in' => 3600]),
            self::API.'/entries*' => Http::response($rows),
        ]);
        $this->realAccount();
        $entries = (new Months(app(PluginManager::class)->context('clicktime', null)))->entries('2026-10');
        $this->assertSame(['1', '2'], array_map('strval', array_keys($entries['9'])), 'gelöschte Buchung fehlt');
    }

    public function test_approvals_matched_by_entry_number(): void
    {
        // Felder wie von ClickTime angekündigt (27.11.2026), erfundene Werte: Buchung 1 genehmigt, Buchung 2
        // genehmigt und danach zurückgenommen (jüngerer Datensatz mit deleted), Buchung 3 ohne Genehmigung
        $entries = [
            ['number' => 1, 'employee_no' => 9, 'day' => '2026-10-01', 'hours' => 8.4, 'entry_type_name' => ['de' => 'Arbeitszeit'], 'deleted' => false],
            ['number' => 2, 'employee_no' => 9, 'day' => '2026-10-02', 'hours' => 8.4, 'entry_type_name' => ['de' => 'Arbeitszeit'], 'deleted' => false],
            ['number' => 3, 'employee_no' => 9, 'day' => '2026-10-05', 'hours' => 8.4, 'entry_type_name' => ['de' => 'Arbeitszeit'], 'deleted' => false],
        ];
        $approvals = [
            ['number' => 1, 'day' => '2026-10-01', 'entry_type_number' => 1000, 'approved_1_by' => 7, 'approved_1_at' => '2026-10-02 09:00:00', 'deleted' => false, 'last_update' => '2026-10-02 09:00:00'],
            ['number' => 2, 'day' => '2026-10-02', 'entry_type_number' => 1000, 'approved_1_by' => 7, 'approved_1_at' => '2026-10-03 09:00:00', 'deleted' => true, 'last_update' => '2026-10-04 10:00:00'],
            ['number' => 2, 'day' => '2026-10-02', 'entry_type_number' => 1000, 'approved_1_by' => 7, 'approved_1_at' => '2026-10-03 09:00:00', 'deleted' => false, 'last_update' => '2026-10-03 09:00:00'],
        ];
        $this->assertSame(['1' => ['by' => '7', 'at' => '2026-10-02 09:00:00', 'type' => '1000', 'level' => 1, 'final' => 1]], Months::latestApprovals($approvals));

        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-abc-123456', 'expires_in' => 3600]),
            self::API.'/entries*' => Http::response($entries),
            self::API.'/approvals*' => Http::response($approvals),
        ]);
        $this->realAccount();
        $months = new Months(app(PluginManager::class)->context('clicktime', null));
        $list = $months->entries('2026-10')['9'];
        $this->assertTrue($months->approvalsAvailable());
        $this->assertSame(['Genehmigt', '7', '2026-10-02 09:00:00'], [$list['1']['approval'], $list['1']['approved_by'], $list['1']['approved_at']]);
        $this->assertSame(['Offen', 'Offen'], [$list['2']['approval'], $list['3']['approval']]);
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/approvals') && str_contains(urldecode($r->url()), 'filters=day::GE::2026-10-01'));
    }

    public function test_multi_level_approvals(): void
    {
        // Felder laut ClickTime API V3 (#228), erfundene Werte: Buchung 1 zweistufig ganz genehmigt, Buchung 2 erst
        // Stufe 1 von 2, Buchung 3 einstufig ohne final_approver_level (gilt als 1)
        $approvals = [
            ['number' => 1, 'day' => '2026-10-01', 'entry_type_number' => 1000, 'approved_1_by' => 7, 'approved_1_at' => '2026-10-02 09:00:00',
                'approved_2_by' => 8, 'approved_2_at' => '2026-10-03 14:00:00', 'approved_3_by' => null, 'approved_3_at' => null,
                'final_approver_level' => 2, 'deleted' => false, 'last_update' => '2026-10-03 14:00:00'],
            ['number' => 2, 'day' => '2026-10-02', 'entry_type_number' => 1000, 'approved_1_by' => 7, 'approved_1_at' => '2026-10-03 09:00:00',
                'approved_2_by' => null, 'approved_2_at' => null, 'final_approver_level' => 2, 'deleted' => false, 'last_update' => '2026-10-03 09:00:00'],
            ['number' => 3, 'day' => '2026-10-05', 'approved_1_by' => 7, 'approved_1_at' => '2026-10-06 09:00:00', 'deleted' => false, 'last_update' => '2026-10-06 09:00:00'],
        ];
        $latest = Months::latestApprovals($approvals);
        $this->assertSame(['8', '2026-10-03 14:00:00', 2, 2], [$latest['1']['by'], $latest['1']['at'], $latest['1']['level'], $latest['1']['final']]);
        $this->assertSame([1, 2], [$latest['2']['level'], $latest['2']['final']]);
        $this->assertSame(1, $latest['3']['final']);

        $entry = Months::normalize(['number' => 1, 'employee_no' => 9, 'day' => '2026-10-01', 'hours' => 8.4]);
        $this->assertSame(['Genehmigt', '2/2', '8'], array_values(array_intersect_key(Months::withApproval($entry, $latest['1']), array_flip(['approval', 'approval_level', 'approved_by']))));
        $this->assertSame(['Teilweise genehmigt', '1/2'], [Months::withApproval($entry, $latest['2'])['approval'], Months::withApproval($entry, $latest['2'])['approval_level']]);
        $this->assertSame('Genehmigt', Months::withApproval($entry, $latest['3'])['approval']);
        $this->assertSame(['Offen', ''], [Months::withApproval($entry, null)['approval'], Months::withApproval($entry, null)['approval_level']]);
    }

    public function test_entries_without_approvals_endpoint(): void
    {
        // /approvals noch nicht freigeschaltet: Buchungen trotzdem, Genehmigungsstatus leer
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-abc-123456', 'expires_in' => 3600]),
            self::API.'/entries*' => Http::response([['number' => 1, 'employee_no' => 9, 'day' => '2026-10-01', 'hours' => 8.4, 'deleted' => false]]),
            self::API.'/approvals*' => Http::response(['message' => 'Forbidden'], 403),
        ]);
        $this->realAccount();
        $months = new Months(app(PluginManager::class)->context('clicktime', null));
        $this->assertSame('', $months->entries('2026-10')['9']['1']['approval']);
        $this->assertFalse($months->approvalsAvailable());
    }

    public function test_mapping_suggestions_are_saved(): void
    {
        Http::fake();
        $this->enable(['demo' => true, 'mapping' => "Arbeitszeit = arbeitszeit\nSollzeit = -"], allowWrite: true);
        $this->signInAs('admin');

        $rows = collect($this->postJson('/plugins/clicktime/aktion/mapping', ['options' => []])->assertOk()->json('rows'))->keyBy('name');
        $this->assertSame('zugeordnet', $rows['Arbeitszeit']['status']);
        $this->assertSame('Vorschlag', $rows['Ferien']['status']);
        $this->assertSame('Ferien', $rows['Ferien']['suggest']);
        $this->assertSame('Pause des Tages', $rows['Pause']['suggest']);
        $this->assertSame('nicht übernehmen', $rows['Sollzeit']['current']);

        $this->postJson('/plugins/clicktime/aktion/mapping', ['options' => [], 'apply' => true, 'selected' => ['ferien', 'pause']])->assertOk()
            ->assertJsonPath('message', fn (string $m): bool => str_starts_with($m, '2 Buchungsarten zugeordnet'));
        $mapping = (string) app(PluginManager::class)->state('clicktime')['settings']['mapping'];
        $this->assertStringContainsString('Ferien = ferien', $mapping);
        $this->assertStringContainsString('Pause = pause', $mapping);
        $this->assertStringContainsString('Arbeitszeit = arbeitszeit', $mapping);
        $this->assertTrue(app(PluginManager::class)->state('clicktime')['settings']['demo'], 'übrige Einstellungen bleiben');
    }

    public function test_compare_with_own_time_tracking(): void
    {
        Http::fake();
        $this->enable(['demo' => true]);
        $this->signInAs('admin');
        $daniel = collect(app(UserRepository::class)->all())->firstWhere('email', 'daniel.probe@sekbuelach.example');
        app(PersonLinks::class)->recordSync((string) $daniel['id'], 'clicktime', 'source', '3');
        $eintraege = app(EintragRepository::class);
        foreach ([['2026-10-01', 'arbeitszeit', 'arbeit', 8.4], ['2026-10-02', 'arbeitszeit', 'arbeit', 6.0], ['2026-10-05', 'ferien', 'abwesenheit', 8.4]] as [$tag, $b, $art, $h]) {
            $eintraege->create(['person_id' => (string) $daniel['id'], 'datum' => $tag, 'monat' => '2026-10', 'art' => $art, 'buchungsart' => $b,
                'kategorie' => $art === 'arbeit' ? 'unterricht' : 'ferien', 'stunden' => $h]);
        }

        $result = $this->postJson('/plugins/clicktime/aktion/compare', ['options' => ['month' => '2026-10', 'person' => '3', 'all' => true]])->assertOk();
        $status = array_column($result->json('rows'), 'status', 'day');
        $this->assertSame('gleich', $status['01.10.2026']);
        $this->assertSame('Abweichung', $status['02.10.2026']);
        $this->assertSame('nur Zeiterfassung', $status['05.10.2026']);
        $this->assertSame('nur ClickTime', $status['06.10.2026']);
        $this->assertStringContainsString('1 Tage gleich, 1 mit Abweichung', (string) $result->json('message'));
        $row = collect($result->json('rows'))->firstWhere('day', '02.10.2026');
        $this->assertSame('Arbeitszeit 8.40', $row['clicktime']);
        $this->assertSame('Arbeitszeit 6.00', $row['own']);

        // Person ohne Zuordnung wird gemeldet
        $this->postJson('/plugins/clicktime/aktion/compare', ['options' => ['month' => '2026-10', 'person' => '4']])->assertOk()
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'Ohne Intranet-Person') && str_contains($m, 'Eva Fiktiv'));
        Http::assertNothingSent();
    }

    public function test_target_time_filtered_by_entry_type_with_fallback(): void
    {
        $sollzeit = fn (?int $number): array => [['employee_no' => 1, 'first_name' => 'Andrea', 'last_name' => 'Muster',
            'cumulative_values' => [['entry_type_name' => ['de' => 'Sollzeit'], 'entry_type_number' => $number, 'hours' => 8.4]]]];
        $filterLiefert = true;
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-abc-123456', 'expires_in' => 3600]),
            self::API.'/cumulatives*' => function (Request $r) use (&$filterLiefert, $sollzeit) {
                $gefiltert = str_contains($r->url(), 'entry_type%3A%3AIN%3A%3A0');

                return Http::response($gefiltert ? ($filterLiefert ? $sollzeit(0) : []) : $sollzeit(null));
            },
        ]);
        $this->realAccount();
        $gefiltert = fn (): int => Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'entry_type'))->count();
        $targets = (new Months(app(PluginManager::class)->context('clicktime', null)))->targets('2026-02', ['1']);
        $this->assertCount(28, $targets['1']);
        $this->assertSame(8.4, $targets['1']['2026-02-01']);
        // ein Aufruf je Tag für alle Personen, alle mit Filter Sollzeit (entry_type 0)
        $this->assertSame(28, $gefiltert());
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'entry_type%3A%3AIN%3A%3A0') && str_contains($r->url(), 'valid_from%3A%3AEQ%3A%3A2026-02-28'));

        // Filter liefert nichts (Nummer leer): nach dem ersten Tag ohne Filter weiter, Sollzeit am Namen erkannt
        $filterLiefert = false;
        $targets = (new Months(app(PluginManager::class)->context('clicktime', null)))->targets('2026-02', ['1']);
        $this->assertCount(28, $targets['1']);
        $this->assertSame(29, $gefiltert());
    }

    public function test_create_employee_with_preview_and_duplicate_check(): void
    {
        Http::fake();
        $this->enable(['demo' => true], true);
        $this->signInAs('admin');
        $demo = ['andrea.muster', 'beat.beispiel', 'daniel.probe', 'eva.fiktiv', 'zora.unbekannt'];
        $person = collect(app(UserRepository::class)->all())->first(fn (array $u): bool => ! in_array(strstr((string) ($u['email'] ?? ''), '@', true), $demo, true) && str_ends_with((string) ($u['email'] ?? ''), '@sekbuelach.example'));
        $links = app(PersonLinks::class);

        $this->postJson('/plugins/clicktime/aktion/employee-create', ['options' => ['person' => 'niemand@sekbuelach.example']])->assertOk()->assertJsonPath('status', 'warning');
        // Vorschau: neu anlegen, nichts gesendet
        $this->postJson('/plugins/clicktime/aktion/employee-create', ['options' => ['person' => $person['email']]])->assertOk()
            ->assertJsonPath('preview', true)
            ->assertJsonPath('rows.0.status', 'neu anlegen')
            ->assertJsonPath('rows.0.employee_no', 'von ClickTime');
        $this->assertNull($links->findPerson('clicktime', '6'));
        // gleiche Personalnummer wie eine bestehende Person: nur verbinden (keine Dublette)
        $this->postJson('/plugins/clicktime/aktion/employee-create', ['options' => ['person' => $person['email'], 'employee_no' => '2']])->assertOk()
            ->assertJsonPath('rows.0.status', fn (string $s): bool => str_starts_with($s, 'verbinden mit Nr. 2'));
        // anlegen: Nummer aus der Antwort in der Datenherkunft
        $this->postJson('/plugins/clicktime/aktion/employee-create', ['options' => ['person' => $person['email']], 'apply' => true])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'Nr. 6'));
        $this->assertSame((string) $person['id'], $links->findPerson('clicktime', '6'));
        $this->postJson('/plugins/clicktime/aktion/employee-create', ['options' => ['person' => $person['email']]])->assertOk()
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'bereits mit ClickTime verbunden'));

        // Person, die es in ClickTime schon gibt (gleiche E-Mail): verbinden
        $andrea = collect(app(UserRepository::class)->all())->firstWhere('email', 'andrea.muster@sekbuelach.example');
        $this->postJson('/plugins/clicktime/aktion/employee-create', ['options' => ['person' => 'andrea.muster@sekbuelach.example'], 'apply' => true])->assertOk()
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'nur verbunden'));
        $this->assertSame((string) $andrea['id'], $links->findPerson('clicktime', '1'));
        Http::assertNothingSent();
    }

    public function test_import_month_into_time_tracking(): void
    {
        Http::fake();
        Storage::fake('local');
        $this->enable(['demo' => true, 'mapping' => "Pause = pause\nSollzeit = -"]);
        $admin = $this->signInAs('admin');
        $andrea = collect(app(UserRepository::class)->all())->firstWhere('email', 'andrea.muster@sekbuelach.example');
        $eintraege = app(EintragRepository::class);
        // von Hand erfasst: bleibt
        $eintraege->create(['person_id' => (string) $andrea['id'], 'datum' => '2026-10-05', 'monat' => '2026-10', 'art' => 'arbeit', 'buchungsart' => 'arbeitszeit', 'kategorie' => 'verwaltung', 'stunden' => 2.0]);

        // ohne Zuordnung: Hinweis; Knopf in der Zeiterfassung fehlt
        $this->postJson('/plugins/clicktime/aktion/import', ['options' => ['month' => '2026-10', 'person' => '1']])->assertOk()->assertJsonPath('status', 'warning');
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page->where('clicktime', null));
        app(PersonLinks::class)->recordSync((string) $andrea['id'], 'clicktime', 'source', '1');
        // Beat (ClickTime 2) ist Vorgesetzter der Abteilung von Andrea (#208)
        $beat = collect(app(UserRepository::class)->all())->firstWhere('email', 'beat.beispiel@sekbuelach.example');
        app(PersonLinks::class)->recordSync((string) $beat['id'], 'clicktime', 'source', '2');

        // Vorschau ändert nichts
        $this->postJson('/plugins/clicktime/aktion/import', ['options' => ['month' => '2026-10', 'person' => '1']])->assertOk()
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'Vorschau 2026-10 – Andrea Muster: 21 neu') && str_contains($m, 'Arbeitszeit (clicktime)'));
        $this->assertCount(1, $eintraege->fuerPersonMonat((string) $andrea['id'], '2026-10'));

        // Knopf in der eigenen Zeiterfassung (Administration) übernimmt
        $this->actingAs(new IntranetUser($andrea));
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page->where('clicktime.nr', '1'));
        $this->post('/zeiterfassung/aus-clicktime', ['monat' => '2026-10'])->assertRedirect();
        $liste = collect($eintraege->fuerPersonMonat((string) $andrea['id'], '2026-10'));
        $this->assertCount(22, $liste);
        // Vorgesetzte aus ClickTime (#208): Andrea leitet ihre Abteilung selbst (Demo) – sich selbst nie als Vorgesetzte
        $this->assertSame([], app(Vorgesetzte::class)->fuer((string) $andrea['id'])['vorgesetzte']);
        $this->assertSame([(string) $beat['id']], Plugin::managerPersonsFor(app(PluginManager::class)->context('clicktime', null), ['3']));
        app(Vorgesetzte::class)->ausQuelle((string) $andrea['id'], [(string) $andrea['id'], (string) $beat['id']], 'clicktime');
        $this->assertSame(['vorgesetzte' => [(string) $beat['id']], 'quelle' => 'clicktime'], app(Vorgesetzte::class)->fuer((string) $andrea['id']));
        $import = $liste->firstWhere('datum', '2026-10-01');
        $this->assertSame(['clicktime', 'ct_arbeitszeit', 'ct:Arbeitszeit', '07:30', '16:24', 8.4], [$import['quelle'], $import['buchungsart'], $import['kategorie'], $import['beginn'], $import['ende'], (float) $import['stunden']]);
        $this->assertSame('Arbeitszeit (clicktime)', app(Buchungsarten::class)->liste()['ct_arbeitszeit']['name']);
        // Genehmigungsstatus aus /approvals je Buchung (#200; Demo: erste Monatshälfte genehmigt, 15.10. zurückgenommen)
        $this->assertSame('Genehmigt', $import['quelle_status']);
        // genehmigende Person (Name aus ClickTime) und Zeitpunkt (#231)
        $this->assertSame(['Beat Beispiel', '2026-10-02 09:00:00'], [$import['genehmigt_von'], $import['genehmigt_am']]);
        $this->assertSame('Offen', $liste->firstWhere('datum', '2026-10-15')['quelle_status']);
        $this->assertNull($liste->firstWhere('datum', '2026-10-15')['genehmigt_von'] ?? null);
        $this->assertSame('Offen', $liste->firstWhere('datum', '2026-10-20')['quelle_status']);
        $this->assertStringContainsString('Arbeitszeit = ct_arbeitszeit', (string) app(PluginManager::class)->state('clicktime')['settings']['mapping']);
        $this->assertNotNull($liste->firstWhere('kategorie', 'verwaltung'), 'von Hand erfasst bleibt');
        // Sollzeit pro Tag (#103) gespeichert und an die Seite übergeben
        $soll = app(Sollzeiten::class)->monat((string) $andrea['id'], '2026-10');
        $this->assertCount(31, $soll);
        $this->assertSame([8.4, 0.0], [$soll['2026-10-01'], $soll['2026-10-03']]);
        $this->assertSame(184.8, round(array_sum($soll), 2));

        // ClickTime führt (#154): keine eigenen Einträge erfassen oder bearbeiten, Felder deaktiviert
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page->where('clicktimeFuehrt', true));
        $this->post('/zeiterfassung', ['datum' => '2026-10-20', 'buchungsart' => 'arbeitszeit', 'kategorie' => 'unterricht', 'stunden' => 2])->assertSessionHasErrors('datum');
        $manuell = $liste->firstWhere('kategorie', 'verwaltung');
        $this->put('/zeiterfassung/eintraege/'.$manuell['id'], ['datum' => '2026-10-05', 'buchungsart' => 'arbeitszeit', 'kategorie' => 'verwaltung', 'stunden' => 3])->assertSessionHasErrors('datum');
        $this->assertCount(22, $eintraege->fuerPersonMonat((string) $andrea['id'], '2026-10'));
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page->where('soll.2026-10-01', 8.4));

        // zweites Mal: nichts doppelt; Korrektur in ClickTime (Demo nach Abschluss) wird nachgeführt
        $this->actingAs($admin);
        Cache::put('clicktime-demo:closed:2026-10', true, 60);
        $this->postJson('/plugins/clicktime/aktion/import', ['options' => ['month' => '2026-10', 'person' => '1', 'apply' => true]])->assertOk()
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, '1 neu, 1 geändert, 1 gelöscht'));
        $this->assertCount(22, $eintraege->fuerPersonMonat((string) $andrea['id'], '2026-10'));
        $this->assertSame(6.0, (float) collect($eintraege->fuerPersonMonat((string) $andrea['id'], '2026-10'))->firstWhere('quelle_id', '101001')['stunden']);

        // eingereichter Monat: gesperrt
        app(MonatRepository::class)->setzen((string) $andrea['id'], '2026-10', ['status' => 'eingereicht']);
        $this->postJson('/plugins/clicktime/aktion/import', ['options' => ['month' => '2026-10', 'person' => '1', 'apply' => true]])->assertJsonPath('status', 'error');
        Http::assertNothingSent();
    }

    public function test_import_moves_pause_to_longest_block(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'token-abc-123456', 'expires_in' => 3600]),
            self::API.'/entries*' => Http::response([
                ['number' => 11, 'employee_no' => 9, 'day' => '2026-10-01', 'time_from' => '07:30:00', 'time_to' => '12:00:00', 'hours' => 4.5, 'entry_type_name' => ['de' => 'Arbeitszeit'], 'entry_type_type' => 'WORK', 'notes' => null, 'deleted' => false],
                ['number' => 12, 'employee_no' => 9, 'day' => '2026-10-01', 'time_from' => '13:00:00', 'time_to' => '18:30:00', 'hours' => 5.5, 'entry_type_name' => ['de' => 'Arbeitszeit'], 'entry_type_type' => 'WORK', 'notes' => 'Elternabend', 'deleted' => false],
                ['number' => 13, 'employee_no' => 9, 'day' => '2026-10-01', 'time_from' => null, 'time_to' => null, 'hours' => -0.5, 'entry_type_name' => ['de' => 'Pause'], 'entry_type_type' => 'WORK', 'notes' => 'Pausenkorrektur', 'deleted' => false],
                ['number' => 14, 'employee_no' => 9, 'day' => '2026-10-02', 'time_from' => null, 'time_to' => null, 'hours' => 8.4, 'entry_type_name' => ['de' => 'Ferien'], 'entry_type_type' => 'HOLIDAYS', 'notes' => null, 'deleted' => false],
            ]),
        ]);
        $this->realAccount();
        $eva = collect(app(UserRepository::class)->all())->firstWhere('email', 'eva.fiktiv@sekbuelach.example');
        $ctx = app(PluginManager::class)->context('clicktime', null);
        (new Importer($ctx))->run((string) $eva['id'], '9', '2026-10', true);
        $liste = collect(app(EintragRepository::class)->fuerPersonMonat((string) $eva['id'], '2026-10'))->keyBy('quelle_id');
        $this->assertCount(3, $liste);
        $this->assertSame([30, 5.0, 'Elternabend'], [$liste['12']['pause_min'], (float) $liste['12']['stunden'], $liste['12']['notiz']]);
        $this->assertNull($liste['11']['pause_min']);
        $this->assertSame(['abwesenheit', 'ferien', 'ferien'], [$liste['14']['art'], $liste['14']['buchungsart'], $liste['14']['kategorie']]);
    }

    public function test_clock_in_out_and_correct_entry(): void
    {
        Http::fake();
        Carbon::setTestNow(Carbon::parse('2026-10-14 08:05', 'Europe/Zurich'));
        $this->enable(['demo' => true, 'mapping' => "Pause = pause\nSollzeit = -"], true);
        $andrea = collect(app(UserRepository::class)->all())->firstWhere('email', 'andrea.muster@sekbuelach.example');
        app(PersonLinks::class)->recordSync((string) $andrea['id'], 'clicktime', 'source', '1');
        $this->actingAs(new IntranetUser($andrea));

        // nicht eingestempelt: nur «Einstempeln»
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page
            ->where('stempel.eingestempelt', false)->where('stempel.schreiben', true)->where('stempel.fehler', null));
        $this->post('/zeiterfassung/ausstempeln')->assertRedirect();
        $this->post('/zeiterfassung/einstempeln')->assertRedirect();
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page
            ->where('stempel.eingestempelt', true)->where('stempel.seit', '08:05'));
        // offene Buchung im Abgleich (Beginn ohne Ende)
        $offen = collect(app(EintragRepository::class)->fuerPersonMonat((string) $andrea['id'], '2026-10'))->firstWhere('beginn', '08:05');
        $this->assertNotNull($offen);

        Carbon::setTestNow(Carbon::parse('2026-10-14 12:00', 'Europe/Zurich'));
        $this->post('/zeiterfassung/ausstempeln')->assertRedirect();
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page->where('stempel.eingestempelt', false));
        $geschlossen = collect(app(EintragRepository::class)->fuerPersonMonat((string) $andrea['id'], '2026-10'))->firstWhere('beginn', '08:05');
        $this->assertSame(['12:00', 3.92], [$geschlossen['ende'], (float) $geschlossen['stunden']]);

        // Korrektur einer Buchung aus ClickTime (PUT /entries), danach Abgleich
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page->where('darfKorrigieren', true));
        $erste = collect(app(EintragRepository::class)->fuerPersonMonat((string) $andrea['id'], '2026-10'))->firstWhere('datum', '2026-10-01');
        $this->put('/zeiterfassung/eintraege/'.$erste['id'].'/clicktime', ['datum' => '2026-10-01', 'beginn' => '08:00', 'ende' => '12:00'])->assertSessionHasNoErrors();
        $korrigiert = collect(app(EintragRepository::class)->fuerPersonMonat((string) $andrea['id'], '2026-10'))->firstWhere('datum', '2026-10-01');
        $this->assertSame(['08:00', '12:00', 4.0], [$korrigiert['beginn'], $korrigiert['ende'], (float) $korrigiert['stunden']]);

        // ohne Schreiben im Plugin: Knöpfe aus, kein Korrigieren
        app(PluginManager::class)->saveSettings('clicktime', ['_allow_write' => false]);
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page->where('stempel.schreiben', false)->where('darfKorrigieren', false));
        $this->post('/zeiterfassung/einstempeln')->assertRedirect();
        $this->assertNull(collect(app(EintragRepository::class)->fuerPersonMonat((string) $andrea['id'], '2026-10'))->firstWhere('beginn', '12:00'));
        Http::assertNothingSent();
        Carbon::setTestNow();
    }

    public function test_correction_needs_right(): void
    {
        Http::fake();
        $this->enable(['demo' => true], true);
        $lp = $this->signInAs('lehrperson');
        app(PersonLinks::class)->recordSync((string) $lp->getAuthIdentifier(), 'clicktime', 'source', '3');
        $this->get('/zeiterfassung?monat=2026-10')->assertInertia(fn (Assert $page) => $page->where('darfKorrigieren', false));
        $this->put('/zeiterfassung/eintraege/x/clicktime', ['datum' => '2026-10-01', 'stunden' => 2])->assertForbidden();
    }

    public function test_log_level_shows_clicktime_answer_on_403(): void
    {
        $jwt = 'eyJhbGciOiJSUzI1NiJ9.'.rtrim(strtr(base64_encode((string) json_encode(['azp' => 'intranet-client-1', 'scope' => 'ENTRIES_READ EMPLOYEES_READ', 'exp' => time() + 3600])), '+/', '-_'), '=').'.signatur';
        Http::fake(function (Request $r) use ($jwt) {
            if ($r->url() === self::TOKEN_URL) {
                return Http::response(['access_token' => $jwt, 'expires_in' => 3600]);
            }
            if (str_contains($r->url(), '/entries') && $r->method() === 'POST') {
                return Http::response(['message' => 'insufficient_scope'], 403, ['WWW-Authenticate' => 'Bearer error="insufficient_scope"']);
            }

            return Http::response([]);
        });
        config(['intranet.server_in_switzerland' => true]);
        $this->enable(['demo' => false, 'endtest' => false, 'customer' => '12345', 'client_id' => 'intranet-client-1', 'client_secret' => 'geheimes-secret-987'], true);
        $andrea = collect(app(UserRepository::class)->all())->firstWhere('email', 'andrea.muster@sekbuelach.example');
        app(PersonLinks::class)->recordSync((string) $andrea['id'], 'clicktime', 'source', '1');
        $this->actingAs(new IntranetUser($andrea));

        // Normal: nur Methode, Pfad, Status
        $this->post('/zeiterfassung/einstempeln')->assertRedirect();
        $run = app(PluginManager::class)->runs('clicktime', 1)[0];
        $this->assertSame('error', $run['status']);
        $this->assertStringNotContainsString('Antwort:', implode("\n", $run['log']));

        // Debug (befristet): Anfrage, Antwort von ClickTime, Token-Scopes – nie das Token selbst
        $this->post('/plugins/clicktime/protokollstufe', ['level' => 'debug'])->assertRedirect();
        $this->assertSame('debug', app(PluginManager::class)->logLevel('clicktime')['level']);
        $this->post('/zeiterfassung/einstempeln')->assertRedirect()->assertInertiaFlash('toast.type', 'error');
        $run = app(PluginManager::class)->runs('clicktime', 1)[0];
        $this->assertStringContainsString('HTTP 403 (insufficient_scope)', $run['message']);
        $this->assertStringContainsString('ENTRIES_WRITE', $run['message']);
        $log = implode("\n", $run['log']);
        $this->assertStringContainsString('Gesendet:', $log);
        $this->assertStringContainsString('Antwort: {"message":"insufficient_scope"}', $log);
        $this->assertStringContainsString('WWW-Authenticate: Bearer error="insufficient_scope"', $log);
        $this->assertStringContainsString('Berechtigungen: ENTRIES_READ EMPLOYEES_READ', $log);
        $this->assertStringNotContainsString($jwt, $log);
        $this->assertStringNotContainsString('geheimes-secret-987', $log);

        // nach 60 Minuten wieder Normal
        Carbon::setTestNow(now()->addMinutes(61));
        $this->assertSame('normal', app(PluginManager::class)->logLevel('clicktime')['level']);
        Carbon::setTestNow();
    }
}
