<?php

namespace Plugins\Clicktime;

use App\Plugins\PluginContext;
use App\Plugins\PluginManager;
use Modules\Zeiterfassung\Buchungsarten;
use Modules\Zeiterfassung\Data\Contracts\EintragRepository;
use Modules\Zeiterfassung\Data\Contracts\MonatRepository;
use Modules\Zeiterfassung\Kategorien;
use Modules\Zeiterfassung\Sollzeiten;
use Modules\Zeiterfassung\Vorgesetzte;
use Modules\Zeiterfassung\Zeitkonto;
use RuntimeException;
use Throwable;

/**
 * Buchungen eines Monats aus ClickTime in die eigene Zeiterfassung übernehmen (#101).
 *
 * - Herkunft je Eintrag: quelle = clicktime, quelle_id = ClickTime-Nr. der Buchung. Erneutes Übernehmen aktualisiert,
 *   in ClickTime gelöschte Buchungen werden entfernt; von Hand erfasste Einträge bleiben unberührt.
 * - Buchungsart über die Mapping-Tabelle; unbekannte ClickTime-Arten werden als «Name (clicktime)» angelegt und
 *   ergänzt. Kategorie bei Arbeit: «ct:<ClickTime-Name>» (Anzeige «Name (clicktime)»).
 * - Pause (eigene Buchung, negative Stunden) → Pause des längsten Arbeitsblocks am Tag.
 * - Sollzeit pro Tag (#103): je Tag eine Abfrage der Kumulative, gespeichert für Soll und Delta der Tagestotale.
 * - Nur Monate «offen» oder «zurück»; gesperrte Monate nur als Vergleich (Nachbuchungen, #164).
 * - Genehmigungsstatus je Buchung als «quelle_status» (#200, #228): «Genehmigt», «Teilweise genehmigt 1/2» oder «Offen»
 *   aus `/approvals`; dazu «genehmigt_von» (Name, sonst «Nr. …») und «genehmigt_am» der höchsten Stufe (#231).
 */
final class Importer
{
    public const QUELLE = 'clicktime';

    /** Verglichene Felder eines Eintrags. */
    private const FIELDS = ['datum', 'art', 'buchungsart', 'kategorie', 'beginn', 'ende', 'pause_min', 'stunden', 'notiz', 'quelle_status', 'genehmigt_von', 'genehmigt_am'];

    public function __construct(private readonly PluginContext $ctx) {}

    /**
     * @return array{changes: list<array{change: string, day: string, before: string, after: string}>, counts: array<string, int>, created_types: list<string>, targets: array{days: int, hours: float}}
     */
    public function run(string $personId, string $employeeNo, string $month, bool $apply, bool $lockedPreview = false): array
    {
        $months = app(MonatRepository::class);
        $status = (string) ($months->status($personId, $month)['status'] ?? 'offen');
        // Gesperrte Monate: nur vergleichen (Nachbuchungen nach dem Abschluss, #164), nie übernehmen
        if (Zeitkonto::gesperrt($status) && ($apply || ! $lockedPreview)) {
            $label = ['visiert' => 'visiert', 'abgeschlossen' => 'in ClickTime abgeschlossen'][$status] ?? 'eingereicht';
            throw new RuntimeException("Der Monat {$month} ist {$label} – Übernehmen nicht möglich.");
        }

        $buchungsarten = app(Buchungsarten::class);
        $own = $buchungsarten->liste();
        $mapping = Mapping::parse((string) $this->ctx->setting('mapping', Mapping::DEFAULT));
        $months = new Months($this->ctx);
        $entries = $months->entries($month, [$employeeNo])[$employeeNo] ?? [];
        try {
            $targets = $months->targets($month, [$employeeNo])[$employeeNo] ?? [];
        } catch (RuntimeException) {
            // Sollzeit fehlt (z. B. Kumulative nicht freigegeben): Buchungen trotzdem übernehmen
            $targets = [];
        }
        if ($apply && $targets !== []) {
            app(Sollzeiten::class)->speichern($personId, $month, $targets, self::QUELLE);
        }
        // Vorgesetzte für die Unterschrift des Monatsrapports (#208); von Hand gesetzte bleiben
        if ($apply) {
            try {
                app(Vorgesetzte::class)->ausQuelle($personId, Plugin::managerPersonsFor($this->ctx, [$employeeNo]), self::QUELLE);
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Unbekannte Buchungsarten: «Name (clicktime)» anlegen und in der Mapping-Tabelle ergänzen
        $created = [];
        foreach ($entries as $e) {
            $target = Mapping::target($mapping, (string) $e['type'], (string) $e['type_name']);
            if ($target !== null && ($target === Mapping::PAUSE || $target === Mapping::SKIP || isset($own[$target]))) {
                continue;
            }
            $name = (string) $e['type_name'];
            $key = 'ct_'.Buchungsarten::schluessel($name);
            $art = in_array((string) $e['category'], ['WORK', ''], true) ? 'arbeit' : 'abwesenheit';
            if ($apply) {
                $buchungsarten->hinzufuegen($key, $name.' (clicktime)', $art);
            }
            $own[$key] = ['name' => $name.' (clicktime)', 'art' => $art, 'aktiv' => true];
            $mapping[Mapping::key($name)] = ['name' => $name, 'target' => $key];
            $created[] = $name;
        }
        if ($created !== [] && $apply) {
            $manager = app(PluginManager::class);
            $id = $this->ctx->manifest->id();
            $manager->saveSettings($id, ['mapping' => Mapping::format($mapping)] + $manager->state($id)['settings']);
        }

        // Namen der genehmigenden Personen (#231), nur wenn Genehmigungen vorliegen
        $approvers = [];
        foreach ($entries as $e) {
            if ((string) ($e['approved_by'] ?? '') !== '') {
                $approvers = Plugin::employeeNames($this->ctx);
                break;
            }
        }

        // Ziel-Einträge aus ClickTime
        /** @var array<string, array<string, mixed>> $wanted */
        $wanted = [];
        $pause = [];
        foreach ($entries as $e) {
            $target = (string) Mapping::target($mapping, (string) $e['type'], (string) $e['type_name']);
            if ($target === Mapping::SKIP) {
                continue;
            }
            if ($target === Mapping::PAUSE) {
                $pause[(string) $e['day']] = ($pause[(string) $e['day']] ?? 0) + (float) $e['hours'];

                continue;
            }
            $art = $own[$target]['art'];
            $wanted[(string) $e['number']] = [
                'datum' => (string) $e['day'],
                'monat' => $month,
                'art' => $art,
                'buchungsart' => $target,
                'kategorie' => $art === 'arbeit' ? Kategorien::CLICKTIME.$e['type_name'] : Buchungsarten::kategorieFuer($target),
                'beginn' => $e['time_from'] !== '' ? (string) $e['time_from'] : null,
                'ende' => $e['time_to'] !== '' ? (string) $e['time_to'] : null,
                'pause_min' => null,
                'stunden' => round((float) $e['hours'], 2),
                'notiz' => ($e['notes'] ?? '') !== '' ? mb_substr((string) $e['notes'], 0, 500) : null,
                // Genehmigungsstatus in ClickTime (#200)
                // (#228: «Teilweise genehmigt 1/2» bei mehrstufiger Genehmigung)
                'quelle_status' => self::status($e),
                // Person und Zeitpunkt der höchsten erreichten Stufe (#231)
                'genehmigt_von' => self::approver($e, $approvers),
                'genehmigt_am' => is_string($e['approved_at'] ?? null) && $e['approved_at'] !== '' ? mb_substr($e['approved_at'], 0, 19) : null,
            ];
        }
        foreach ($pause as $day => $hours) {
            $longest = null;
            foreach ($wanted as $nr => $w) {
                if ($w['datum'] === $day && $w['art'] === 'arbeit' && ($longest === null || (float) $w['stunden'] > (float) $wanted[$longest]['stunden'])) {
                    $longest = $nr;
                }
            }
            if ($longest !== null) {
                $wanted[$longest]['pause_min'] = (int) round(-$hours * 60);
                $wanted[$longest]['stunden'] = round((float) $wanted[$longest]['stunden'] + $hours, 2);
            }
        }

        // Vergleich mit bereits übernommenen Einträgen
        $repo = app(EintragRepository::class);
        $existing = [];
        foreach ($repo->fuerPersonMonat($personId, $month) as $row) {
            if (($row['quelle'] ?? null) === self::QUELLE && (string) ($row['quelle_id'] ?? '') !== '') {
                $existing[(string) $row['quelle_id']] = $row;
            }
        }
        $changes = [];
        $counts = ['neu' => 0, 'geändert' => 0, 'unverändert' => 0, 'gelöscht' => 0];
        foreach ($wanted as $nr => $w) {
            $old = $existing[$nr] ?? null;
            if ($old === null) {
                $counts['neu']++;
                $changes[] = ['change' => 'neu', 'day' => (string) $w['datum'], 'before' => '–', 'after' => self::describe($w, $own)];
                if ($apply) {
                    $repo->create(['person_id' => $personId, 'projekt' => null, 'quelle' => self::QUELLE, 'quelle_id' => (string) $nr] + $w);
                }
            } elseif (self::differs($old, $w)) {
                $counts['geändert']++;
                $changes[] = ['change' => 'geändert', 'day' => (string) $w['datum'], 'before' => self::describe($old, $own), 'after' => self::describe($w, $own)];
                if ($apply) {
                    $repo->update((string) $old['id'], $w);
                }
            } else {
                $counts['unverändert']++;
            }
        }
        foreach ($existing as $nr => $old) {
            if (! isset($wanted[$nr])) {
                $counts['gelöscht']++;
                $changes[] = ['change' => 'gelöscht', 'day' => (string) $old['datum'], 'before' => self::describe($old, $own), 'after' => '–'];
                if ($apply) {
                    $repo->delete((string) $old['id']);
                }
            }
        }
        usort($changes, fn (array $a, array $b): int => [$a['day'], $a['change']] <=> [$b['day'], $b['change']]);
        $this->ctx->log(($apply ? 'Übernommen' : 'Vorschau').": {$counts['neu']} neu, {$counts['geändert']} geändert, {$counts['gelöscht']} gelöscht.");

        return ['changes' => $changes, 'counts' => $counts, 'created_types' => $created,
            'targets' => ['days' => count($targets), 'hours' => round(array_sum($targets), 2)]];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private static function differs(array $a, array $b): bool
    {
        foreach (self::FIELDS as $f) {
            $x = $a[$f] ?? null;
            $y = $b[$f] ?? null;
            if ($f === 'stunden' ? abs((float) $x - (float) $y) > 0.004 : (string) ($x ?? '') !== (string) ($y ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $e
     * @param  array<string, array{name: string, art: string, aktiv: bool}>  $own
     */
    private static function describe(array $e, array $own): string
    {
        $b = (string) ($e['buchungsart'] ?? '');
        $time = ($e['beginn'] ?? null) ? " {$e['beginn']}–{$e['ende']}" : '';
        $pause = ($e['pause_min'] ?? null) ? " (−{$e['pause_min']} min)" : '';

        return ($own[$b]['name'] ?? $b).' '.number_format((float) ($e['stunden'] ?? 0), 2, '.', "'").' h'.$time.$pause;
    }

    /**
     * Name der genehmigenden Person (#231): aus den ClickTime-Mitarbeitenden, sonst «Nr. …»; null ohne Genehmigung.
     *
     * @param  array<string, mixed>  $e
     * @param  array<string, string>  $names  Nr. → Name
     */
    private static function approver(array $e, array $names): ?string
    {
        $no = is_scalar($e['approved_by'] ?? null) ? (string) $e['approved_by'] : '';

        return $no !== '' ? mb_substr($names[$no] ?? "Nr. {$no}", 0, 100) : null;
    }

    /**
     * Genehmigungsstatus für «quelle_status» (#200, #228): «Genehmigt», «Teilweise genehmigt 1/2», «Offen» oder null.
     *
     * @param  array<string, mixed>  $e
     */
    private static function status(array $e): ?string
    {
        $status = is_string($e['approval'] ?? null) ? $e['approval'] : '';
        if ($status === Months::PARTIAL && is_string($e['approval_level'] ?? null) && $e['approval_level'] !== '') {
            $status .= ' '.$e['approval_level'];
        }

        return $status !== '' ? mb_substr($status, 0, 100) : null;
    }
}
