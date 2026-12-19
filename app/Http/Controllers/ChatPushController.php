<?php

namespace App\Http\Controllers;

use App\Services\ChatEvent;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class ChatPushController extends Controller
{
    public function __invoke(Request $request)
    {
        try {
            $accepted = ChatEvent::accept($request->getContent(), $request->header('X-Solo-Time', ''),
                $request->header('X-Solo-Signature', ''));
        } catch (\UnexpectedValueException $e) {
            abort(403);
        }
        return $accepted ? response()->noContent() : response()->noContent()->header('X-Solo-Chat', 'sender-rejected');
    }
}
