<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class CheckLogin
{
    private const READ_ONLY_POSTS = [
        'adminNotificationList', 'roomsListWeb', 'interestList', 'profileVerificationList',
        'userReportList', 'userListWeb', 'verifiedUserList', 'verifiedUserBySubscriptionList',
        'moderatorsList', 'userPostsList', 'faqsList', 'faqsTypeList', 'usernameRestrictList',
        'reportList', 'reportPostList', 'allPostsList', 'allRoomUsersListTableWeb',
        'roomMembersListTableWeb', 'roomCoAdminTableWeb', 'userRoomsOwnTable', 'userRoomInTable',
        'categoryList', 'userStoryList', 'allStoriesList', 'usernameRestrictionsList', 'postList', 'reelList', 'userReelList', 'reelReportList', 'storiesListWeb',
        'fetchPostComment', 'fetchCommentsInReelModal', 'musicList', 'musicCategoryList',
    ];

    public function handle(Request $request, Closure $next)
    {
        if (!$request->session()->get('user_name')) {
            return redirect(url('/'));
        }

        $readOnly = $request->isMethodSafe() || in_array($request->route()->getName(), self::READ_ONLY_POSTS, true);
        if (!$readOnly && (int) $request->session()->get('user_type') !== 1) {
            abort(403);
        }

        return $next($request)->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
        ]);
    }
}
