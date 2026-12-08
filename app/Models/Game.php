<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Game extends Model
{
    protected $fillable = ['name'];

    /**
     * 表記ゆれを比べるための形（設計書11.6）。空白を除き、全角英数・空白は半角に、半角カナは全角に、英字は小文字にする。
     * 画面側（partials/game-picker.blade.php の normalize）と同じ考え方。
     */
    public static function normalizeName(string $name): string
    {
        return preg_replace('/\s+/u', '', mb_strtolower(mb_convert_kana(trim($name), 'asKV')));
    }

    /**
     * 表記ゆれを除けば同じ名前の、登録済みのゲーム。
     */
    public static function findSameName(string $name): ?self
    {
        $key = self::normalizeName($name);

        return self::orderBy('id')->get()->first(fn (self $game) => self::normalizeName($game->name) === $key);
    }

    /**
     * 区切りのゲーム欄に保存してよい名前か（設計書11.6）。空（未設定）、登録済みのゲーム、今の値から変えていないもの。
     * 「変えていない」を許すのは、旧DBにゲームに無い名前が残っている区切りを、そのまま保存できるようにするため。
     */
    public static function isSelectableName(?string $name, ?string $current = null): bool
    {
        $name = trim((string) $name);

        return $name === '' || $name === trim((string) $current) || self::where('name', $name)->exists();
    }
}
