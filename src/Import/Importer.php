<?php
declare(strict_types=1);

namespace App\Import;

use App\Config;
use App\Db;
use App\People\Ledger;
use App\Util\CsvRecords;
use App\Util\XlsxSheet;
use App\Web\UserError;

/**
 * 落としたファイルを中身で見分けて取り込む。
 *  シフトークの交通費・経費（CSV か Excel）／関信越スタッフ情報（スタッフコードと名前）／総合シフト（1タブ分）
 *  新しいフォームの回答のシート（交通費・宿泊費／領収書／パートナー会社の領収書）／会社の旧フォーム「交通費集計」の回答のシート（12月の2回目まで）
 *  Excel はシートを全部見る（回答のスプレッドシートを丸ごと書き出した物でもよい）
 * 同じファイルは2回目を入れない。新しい書き出しは、同じ期間の前の行を置き換える（前の行は残し、今の物でなくする）。
 */
final class Importer
{
    public const MAX_BYTES = 20_000_000;

    /** @return array{id:int, kind:string, label:string, rows:int, changed:int, unlinked:int, notes:list<string>} */
    public static function import(string $fileName, string $bytes): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new UserError('ファイルが空か容量超過です（20MB まで）');
        }
        if (LineReports::looks($bytes)) {
            return self::line($fileName, $bytes);
        }
        $found = [];
        foreach (self::tables($fileName, $bytes) as $t) {
            $k = self::detect($t['header'], $t['rows']);
            if ($k !== null) {
                $found[] = [$k, $t];
            }
        }
        if ($found === []) {
            foreach (self::tables($fileName, $bytes) as $t) {
                if (in_array('シフト稼動日', $t['header'], true) && in_array('報告書No.', $t['header'], true)) {
                    throw new UserError('「' . $fileName . '」はシフトークの「シフト報告書」（日報）で、交通費・経費が入っていないため取り込みませんでした。フロンチャーから届く交通費（download_transportations）と経費（download_expenses）の CSV を取り込んでください');
                }
            }
            throw new UserError('「' . $fileName . '」の種類を判別できませんでした。シフトーク・フォーム回答シート・交通費集計（旧フォーム）・スタッフ情報・総合シフト・LINE トーク履歴のいずれかを取り込んでください');
        }
        if (count($found) === 1) {
            return self::one($fileName, $bytes, $found[0][0], $found[0][1]);
        }
        $all = ['id' => 0, 'kind' => '', 'label' => '', 'rows' => 0, 'changed' => 0, 'unlinked' => 0, 'notes' => []];
        $labels = [];
        $errors = [];
        foreach ($found as [$k, $t]) {
            try {
                $r = self::one($fileName, $bytes, $k, $t, $t['sheet']);
            } catch (UserError $e) {
                $errors[] = $e->getMessage();
                continue;
            }
            $all['id'] = $all['id'] ?: $r['id'];
            $all['kind'] = $all['kind'] ?: $r['kind'];
            $labels[] = $r['label'] . ' ' . $r['rows'] . '件';
            foreach (['rows', 'changed', 'unlinked'] as $f) {
                $all[$f] += $r[$f];
            }
            $all['notes'] = array_merge($all['notes'], array_map(fn($x) => $t['sheet'] . '：' . $x, $r['notes']));
        }
        if ($labels === []) {
            throw new UserError(implode(' ', $errors));
        }
        $all['label'] = implode('・', $labels);
        $all['notes'] = array_merge($all['notes'], $errors);
        return $all;
    }

    /** 見分けた表を1つ入れる @return array{id:int, kind:string, label:string, rows:int, changed:int, unlinked:int, notes:list<string>} */
    private static function one(string $fileName, string $bytes, string $kind, array $table, string $sheet = ''): array
    {
        $file = hash('sha256', $bytes);
        $sha = $sheet === '' ? $file : hash('sha256', $file . "\0" . $sheet);
        $shown = $sheet === '' ? $fileName : $fileName . '（' . $sheet . '）';
        $dup = Db::one('SELECT id, created_at FROM imports WHERE kind = ? AND sha256 = ?', [$kind, $sha]);
        if ($dup !== null) {
            throw new UserError('「' . $shown . '」は ' . date('n/j G:i', strtotime($dup['created_at'])) . ' に取込済です（同一内容）');
        }
        $fileName = $shown;
        // スタッフ情報はログインPW・生年月日などが入っているので、元のファイルは残さない（名前・コード・読みだけ使う）
        $rel = '';
        if ($kind !== 'staff') {
            $rel = 'imports/' . substr($file, 0, 2) . '/' . $file . '.' . (str_starts_with($bytes, "PK\x03\x04") ? 'xlsx' : 'csv');
            $abs = rtrim((string) Config::get('storage_dir'), '/') . '/' . $rel;
            @mkdir(dirname($abs), 0700, true);
            file_put_contents($abs, $bytes);
        }

        return Db::tx(function () use ($kind, $fileName, $sha, $rel, $table): array {
            $id = Db::insert('INSERT INTO imports (kind, file_name, sha256, path) VALUES (?, ?, ?, ?)', [$kind, mb_substr($fileName, 0, 255), $sha, $rel]);
            $r = match ($kind) {
                'shiftalk_transport', 'shiftalk_expense' => Shiftalk::import($id, $kind, $table),
                'staff' => self::staff($table),
                'shift' => ShiftSheet::import($id, $table, $fileName),
                'old_travel' => OldTravel::import($table),
                'form_travel', 'form_receipt', 'form_partner' => FormSheet::import(substr($kind, 5), $table),
            };
            Db::exec('UPDATE imports SET rows_in = ?, period_from = ?, period_to = ?, summary = ? WHERE id = ?', [
                $r['rows'], $r['from'] ?? null, $r['to'] ?? null,
                json_encode(['changed' => $r['changed'], 'unlinked' => $r['unlinked'], 'notes' => $r['notes']], JSON_UNESCAPED_UNICODE), $id,
            ]);
            return ['id' => $id, 'kind' => $kind, 'label' => self::label($kind)] + $r;
        });
    }

    /** LINE のトーク履歴：実施報告だけ読む。ほかの発言と元のファイルは残さない */
    public static function line(string $fileName, string $bytes, ?array $messages = null): array
    {
        $messages ??= LineReports::messages($bytes);
        return Db::tx(function () use ($fileName, $bytes, $messages): array {
            $id = Db::insert('INSERT INTO imports (kind, file_name, sha256, path) VALUES (?, ?, ?, ?)', ['line', mb_substr($fileName, 0, 255), hash('sha256', $bytes . microtime()), '']);
            $r = LineReports::store($messages, $id);
            // ネームは決めたトークの物だけ読む（ほかのトークの名前を台帳・シフトに混ぜない）。見出しの無いテキストは今までどおり
            $flat = fn(string $s): string => (string) preg_replace('/\s+/u', '', $s);
            $talk = preg_match('/^(?:\x{FEFF})?\[LINE\]\s*(.+?)のトーク履歴/u', mb_substr($bytes, 0, 300), $tm) ? trim($tm[1]) : null;
            $talks = array_map($flat, LineNames::talks());
            $client = $talk !== null && $talks !== [] ? array_search($flat($talk), $talks, true)
                : (str_contains($fileName . mb_substr($bytes, 0, 300), 'ネクセル') ? 'nexcel' : 'frontier');
            $n = $client === false ? ['seen' => 0] : LineNames::store(array_map(fn(array $m): array => $m + ['client' => $client], $messages));
            $notes = $r['seen'] === 0 && $n['seen'] === 0 ? [$client === false
                ? '「' . $talk . '」は実施報告もネームも無いトークのため、何も読んでいません（ネームは決めたトークの物だけ読みます）'
                : '実施報告（○/○ 店舗名… スタッフ名→…）もネーム（店 日／DL：名前（カナ））も見つかりませんでした'] : [];
            if ($n['seen'] > 0) {
                $notes[] = sprintf('ネーム %d件を読みました（同じ枠は後の発言を使う）', $n['seen']);
            }
            Db::exec('UPDATE imports SET rows_in = ?, period_from = ?, period_to = ?, summary = ? WHERE id = ?', [
                $r['rows'], $r['from'], $r['to'], json_encode(['changed' => $r['rows'], 'unlinked' => 0, 'notes' => $notes, 'seen' => $r['seen']], JSON_UNESCAPED_UNICODE), $id,
            ]);
            return ['id' => $id, 'kind' => 'line', 'label' => self::label('line'), 'rows' => $r['rows'], 'changed' => 0, 'unlinked' => 0, 'notes' => $notes];
        });
    }

    public static function label(string $kind): string
    {
        return ['shiftalk_transport' => 'シフトーク・交通費', 'shiftalk_expense' => 'シフトーク・経費', 'staff' => '関信越スタッフ情報', 'shift' => '総合シフト', 'form' => 'フォーム', 'line' => 'LINE 実施報告',
            'old_travel' => '交通費集計（旧フォーム）', 'form_travel' => 'フォームの回答・交通費・宿泊費', 'form_receipt' => 'フォームの回答・領収書', 'form_partner' => 'フォームの回答・パートナー会社の領収書'][$kind] ?? $kind;
    }

    /** @return array{header:list<string>, rows:list<array{line:int, cells:list<string>}>} */
    public static function table(string $fileName, string $bytes): array
    {
        $t = self::tables($fileName, $bytes)[0] ?? ['header' => [], 'rows' => []];
        return ['header' => $t['header'], 'rows' => $t['rows']];
    }

    /** Excel はシートごと（空のシートは飛ばす） @return list<array{sheet:string, header:list<string>, rows:list<array{line:int, cells:list<string>}>}> */
    public static function tables(string $fileName, string $bytes): array
    {
        if (str_starts_with($bytes, "PK\x03\x04")) {
            $tmp = tempnam(sys_get_temp_dir(), 'imp');
            file_put_contents($tmp, $bytes);
            try {
                $sheets = XlsxSheet::read($tmp);
            } catch (\RuntimeException|\ValueError|\ErrorException $e) {
                throw new UserError('「' . $fileName . '」を Excel として読めませんでした（壊れているか、途中までしか届いていない可能性があります）。Excel で開いて保存し直すか、CSV で書き出して取り込んでください');
            } finally {
                @unlink($tmp);
            }
            $out = [];
            foreach ($sheets as $name => $rows) {
                $rows = array_values(array_filter($rows, fn(array $r): bool => trim(implode('', $r['cells'])) !== ''));
                if ($rows === []) {
                    continue;
                }
                $t = ['sheet' => (string) $name, 'header' => array_map('trim', $rows[0]['cells']), 'rows' => array_slice($rows, 1)];
                // 見出しの行：「スタッフコード」か「明細番号」を含む最初の行（アカウント一覧は3行目が見出し）
                foreach ($rows as $i => $r) {
                    $c = array_map('trim', $r['cells']);
                    if (array_intersect($c, ['スタッフコード', 'スタッフID', '明細番号']) !== []) {
                        $t = ['sheet' => (string) $name, 'header' => $c, 'rows' => array_slice($rows, $i + 1)];
                        break;
                    }
                }
                $out[] = $t;
            }
            return $out;
        }
        $t = CsvRecords::read($bytes);
        return [['sheet' => '', 'header' => array_map('trim', $t['header']), 'rows' => $t['rows']]];
    }

    public static function detect(array $header, array $rows): ?string
    {
        $h = array_flip($header);
        if (isset($h['交通手段'], $h['スタッフ名'], $h['シフト日'])) {
            return 'shiftalk_transport';
        }
        if (isset($h['経費種別'], $h['スタッフ名'], $h['シフト日'])) {
            return 'shiftalk_expense';
        }
        if ((isset($h['スタッフコード']) || isset($h['スタッフID'])) && isset($h['苗字'], $h['名前'])) {
            return 'staff';
        }
        if (ShiftSheet::looks($header, $rows)) {
            return 'shift';
        }
        if (OldTravel::looks($header)) {
            return 'old_travel';
        }
        $form = FormSheet::form($header);
        if ($form !== null) {
            return 'form_' . $form;
        }
        return null;
    }

    /** 関信越スタッフ情報・アカウント一覧：コードと名前と読みだけを使う（電話・メール・パスワードは読まない） */
    private static function staff(array $t): array
    {
        $col = array_flip($t['header']);
        $get = static fn(array $c, string $k): string => isset($col[$k]) ? \App\Util\Text::trim((string) ($c[$col[$k]] ?? '')) : '';
        $n = $changed = $unlinked = 0;
        $notes = [];
        foreach ($t['rows'] as $r) {
            $c = $r['cells'];
            // シフトークの明細はスタッフコード。本物の表で ID の列が写し間違い（2人が同じ ID）だったので、コードを先に見る
            $code = $get($c, 'スタッフコード') ?: $get($c, 'スタッフID');
            $name = trim($get($c, '苗字') . ' ' . $get($c, '名前'));
            // 先方は新しい人の名前が決まる前に「フロンチャー テスト」の名前でアカウントを作り、あとで名前だけ変える（10/16）
            if (!preg_match('/^fro\d{3,}$/i', $code) || $code === 'fro000' || Ledger::key($name) === '' || str_contains($name, 'テスト')) {
                continue;
            }
            $n++;
            $kana = trim($get($c, 'よみ（苗字）') . ' ' . $get($c, 'よみ（なまえ）'));
            $res = Ledger::resolveCode(strtolower($code), $name, null, 'staff', 'スタッフ情報');
            if ($res['person_id'] === null && $res['reason'] === 'none') {
                $id = Ledger::addFromUnlinked($name, ['kana' => mb_convert_kana($kana, 'C')]);
                Ledger::linkCode($id, strtolower($code), $name);
                $changed++;
                continue;
            }
            if ($res['person_id'] === null) {
                $unlinked++;
                $notes[] = $code . ' ' . $name . '：' . ($res['reason'] === 'code' ? 'コードが前と別の名前に付いている（付け替え？）' : '台帳の誰か決められない');
                continue;
            }
            if ($kana !== '') {
                $changed += Db::exec('UPDATE people SET kana = ? WHERE id = ? AND kana = ""', [mb_convert_kana($kana, 'C'), $res['person_id']]);
            }
        }
        return ['rows' => $n, 'changed' => $changed, 'unlinked' => $unlinked, 'notes' => $notes];
    }
}
