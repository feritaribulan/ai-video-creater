<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MusicTrack;
use App\Services\Render\VideoRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MusicController extends Controller
{
    public function index()
    {
        return MusicTrack::latest()->get();
    }

    public function store(Request $request, VideoRenderer $video)
    {
        $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'file' => ['required', 'file', 'mimes:mp3,m4a,aac,wav,ogg', 'max:30720'],
        ]);

        $file = $request->file('file');
        $path = $file->store('music', 'public');

        $track = MusicTrack::create([
            'name' => $request->input('name') ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'path' => $path,
            'duration' => $video->audioDuration(Storage::disk('public')->path($path)) ?: null,
        ]);

        return response()->json($track, 201);
    }

    public function destroy(MusicTrack $music)
    {
        Storage::disk('public')->delete($music->path);
        $music->delete();

        return response()->noContent();
    }
}
