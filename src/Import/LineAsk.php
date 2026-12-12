<?php
declare(strict_types=1);

namespace App\Import;

use App\Db;

/**
 * 画面の「LINE 更新」：押すと頼みが1つ残り、Mac の30分おきの取り込み（every30）が1分おきに見に来て、すぐ取り込む。
 * 取り込んだ LINE が /hook/line に届いたら済み。Mac が見に来ていなければ「止まっている」と出す
 */
final class LineAsk
{
    /** これより前の頼みは、届かなくても待たない（押し直せる） */
    private const WAIT = '-2 hours';
    /** Mac はこの間隔より長く見に来ないと止まっている */
    private const MAC = '-5 minutes';

    /** @return array{new:bool, at:string} */
    public static function ask(?int $userId): array
    {
        $o = self::open();
        if ($o !== null) {
            return ['new' => false, 'at' => $o['asked_at']];
        }
        Db::exec('INSERT INTO line_asks (user_id, asked_at) VALUES (?, ?)', [$userId, date('Y-m-d H:i:s')]);
        return ['new' => true, 'at' => date('Y-m-d H:i:s')];
    }

    /** 待っている頼み（2時間以内で、まだ届いていない物） */
    public static function open(): ?array
    {
        $o = Db::one('SELECT * FROM line_asks WHERE done_at IS NULL AND asked_at >= ? ORDER BY id DESC LIMIT 1', [date('Y-m-d H:i:s', strtotime(self::WAIT))]);
        $line = $o === null ? null : Db::value("SELECT MAX(created_at) FROM imports WHERE kind = 'line'");
        if ($line !== null && strtotime((string) $line) >= strtotime((string) $o['asked_at'])) {
            self::done();
            return null;
        }
        return $o;
    }

    /**
     * Mac が見に来た。last は Mac の最後の取り込みの様子（step・why・at）。頼みがあれば返し、受け取った印をつける
     * @return array{id:int, at:string}|null
     */
    public static function poll(array $last): ?array
    {
        $step = mb_substr((string) ($last['step'] ?? ''), 0, 30);
        $note = mb_substr((string) ($last['why'] ?? $last['error'] ?? $last['state'] ?? ''), 0, 200);
        $at = strtotime((string) ($last['at'] ?? '')) ?: null;
        Db::exec('INSERT INTO line_mac (id, polled_at, last_step, last_note, last_at) VALUES (1, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE polled_at = VALUES(polled_at), last_step = VALUES(last_step), last_note = VALUES(last_note), last_at = VALUES(last_at)',
            [date('Y-m-d H:i:s'), $step, $note, $at !== null ? date('Y-m-d H:i:s', $at) : null]);
        $o = self::open();
        if ($o === null) {
            return null;
        }
        if ($o['seen_at'] === null) {
            Db::exec('UPDATE line_asks SET seen_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), (int) $o['id']]);
        }
        return ['id' => (int) $o['id'], 'at' => (string) $o['asked_at']];
    }

    /** LINE が届いた：待っている頼みは全部済み */
    public static function done(): void
    {
        Db::exec('UPDATE line_asks SET done_at = ? WHERE done_at IS NULL', [date('Y-m-d H:i:s')]);
    }

    /**
     * 上の帯のボタンに出す様子
     * @return array{st:string, word:string, title:string}
     */
    public static function state(): array
    {
        $fmt = static fn(?string $v): string => $v === null ? '' : (date('Y-m-d', strtotime($v)) === date('Y-m-d') ? date('G:i', strtotime($v)) : date('n/j G:i', strtotime($v)));
        try {
            $line = Db::value("SELECT MAX(created_at) FROM imports WHERE kind = 'line'");
            $o = self::open();
            $mac = Db::one('SELECT * FROM line_mac WHERE id = 1');
        } catch (\Throwable) {
            return ['st' => 'off', 'word' => 'LINE', 'title' => ''];
        }
        $alive = $mac !== null && strtotime((string) $mac['polled_at']) >= strtotime(self::MAC);
        $macSay = $mac === null ? 'Mac はまだ一度も見に来ていない' : 'Mac が最後に見に来たのは ' . $fmt((string) $mac['polled_at']);
        $skip = $mac !== null && $mac['last_step'] === 'skip' && $mac['last_note'] !== '' ? '（見送り：' . $mac['last_note'] . '）' : '';
        if ($o !== null) {
            if (!$alive) {
                return ['st' => 'bad', 'word' => 'LINE 頼んだ・Mac が止まっている', 'title' => $macSay . '。Mac で30分おきの取り込みを動かす（line-sync の autostart.sh on）'];
            }
            return $o['seen_at'] === null
                ? ['st' => 'wait', 'word' => 'LINE 頼んだ ' . $fmt((string) $o['asked_at']), 'title' => 'Mac が1分以内に始める' . $skip]
                : ['st' => 'wait', 'word' => 'LINE 取り込み中' . $skip, 'title' => 'Mac が ' . $fmt((string) $o['seen_at']) . ' に受け取った。数分で届く'];
        }
        $stale = $line === null || strtotime((string) $line) < strtotime('-2 hours');
        $word = 'LINE ' . ($line === null ? 'まだ' : $fmt((string) $line));
        return ['st' => $stale ? 'bad' : 'ok', 'word' => $word,
            'title' => ($stale ? '2時間以上届いていない。未提出と「実施報告が無い日」が正しく出ない。' : '') . '押すと Mac がすぐ取り込む。' . ($alive ? '' : $macSay)];
    }
}
