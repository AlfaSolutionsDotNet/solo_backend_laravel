<?php

namespace App\Http\Middleware;

use App\Models\Room;
use App\Models\RoomUser;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class CheckHeader
{
    private const PUBLIC_ROUTES = ['addUser', 'checkUsername', 'fetchSetting', 'fetchFAQs', 'locations'];

    private const USER_ACTOR_ROUTES = [
        'editProfile', 'deleteUser', 'addPost', 'fetchReelById', 'logOut', 'uploadReel', 'deleteReel', 'likeDislikeReel',
        'addComment', 'addReelComment', 'deleteComment', 'likeDislikeComment', 'likePost', 'dislikePost', 'reportPost', 'deleteMyPost',
        'reportReel', 'profileVerification', 'createStory', 'viewStory', 'fetchSavedMusic', 'joinOrRequestRoom',
        'getInvitationList', 'acceptInvitation', 'rejectInvitation', 'inviteUserToRoom',
        'leaveThisRoom', 'deleteRoom', 'reportRoom', 'fetchRoomDetail',
        'muteUnmuteRoomNotification', 'fetchRoomsIAmIn', 'fetchRoomsList', 'fetchRandomRooms',
    ];

    private const ROOM_MANAGER_ROUTES = [
        'editRoom', 'acceptRoomRequest', 'rejectRoomRequest', 'fetchRoomRequestList',
        'removeUserFromRoom', 'makeRoomAdmin', 'removeAdminFromRoom',
    ];

    public function handle(Request $request, Closure $next)
    {
        $route = basename($request->route()->uri());
        if (in_array($route, self::PUBLIC_ROUTES, true)) {
            return $next($request);
        }

        $value = $request->bearerToken();
        $token = $value ? PersonalAccessToken::findToken($value) : null;
        $actor = $token?->tokenable;
        if (!$actor instanceof User || !$token->can('mobile')
            || $token->created_at?->lt(now()->subDays(90))) {
            return response()->json(['status' => false, 'message' => 'Please sign in again.'], 401);
        }
        if ((int) $actor->is_block === 1) {
            return $this->forbidden();
        }

        $actor->withAccessToken($token);
        $request->setUserResolver(static fn () => $actor);
        $moderator = str_starts_with($request->route()->uri(), 'api/Moderator/');
        if ($moderator && (int) $actor->is_moderator !== 1) {
            return $this->forbidden();
        }

        $fields = $route === 'fetchProfile' ? [] : ['my_user_id'];
        if ($moderator || in_array($route, self::USER_ACTOR_ROUTES, true)) {
            $fields[] = 'user_id';
        }
        if ($route === 'createRoom') {
            $fields[] = 'admin_id';
        }
        if ($route === 'rateUser') {
            $fields[] = 'rated_by_user_id';
        }
        foreach ($fields as $field) {
            if ($request->has($field) && (!is_scalar($request->input($field)) || (string) $request->input($field) !== (string) $actor->id)) {
                return $this->forbidden();
            }
        }

        if (in_array($route, self::ROOM_MANAGER_ROUTES, true)) {
            $room = Room::find($request->integer('room_id'));
            $owner = $room && (int) $room->admin_id === (int) $actor->id;
            $admin = $room && RoomUser::where('room_id', $room->id)
                ->where('user_id', $actor->id)->where('type', 3)->exists();
            if (!$owner && (!$admin || in_array($route, ['editRoom', 'makeRoomAdmin', 'removeAdminFromRoom'], true))) {
                return $this->forbidden();
            }
        }

        return $next($request);
    }

    private function forbidden()
    {
        return response()->json(['status' => false, 'message' => 'You do not have permission to do this.'], 403);
    }
}
