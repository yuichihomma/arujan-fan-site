<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Game;
use Illuminate\Http\Request;

class GameController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        // 表記ゆれだけが違う名前（例: 「スプラトゥーン３」と「スプラトゥーン3」）は、新しく作らず登録済みのほうを返す（設計書11.6）
        $name = trim($validated['name']);
        $game = Game::findSameName($name);
        $created = false;
        if (!$game) {
            $game = Game::create(['name' => $name]);
            $created = true;
        }

        return response()->json(['id' => $game->id, 'name' => $game->name, 'created' => $created]);
    }
}
