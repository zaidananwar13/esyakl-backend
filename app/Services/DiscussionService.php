<?php

namespace App\Services;

use App\Models\ClassDiscussion;
use App\Models\Comment;
use App\Models\DiscussionView;
use App\Models\Kelas;
use App\Models\LikePost;
use App\Models\User;
use App\Services\Security\UserHtmlSanitizer;

class DiscussionService
{
    private UserHtmlSanitizer $sanitizer;

    public function __construct(?UserHtmlSanitizer $sanitizer = null)
    {
        $this->sanitizer = $sanitizer ?? new UserHtmlSanitizer();
    }
    public function getClasses(): array
    {
        return Kelas::select('id_class as id', 'title as class')->get()->toArray();
    }

    public function markAsViewed(int $userId, int $discussionId): bool
    {
        return (bool) DiscussionView::updateOrCreate(
            ['id_user' => $userId, 'id_discussion' => $discussionId],
            ['id_user' => $userId, 'id_discussion' => $discussionId]
        );
    }

    public function getDiscussionsByClass(int $classId, int $userId): array
    {
        $discussions = ClassDiscussion::where('id_class', $classId)->get();
        $result = [];

        if ($discussions->isEmpty()) {
            return $result;
        }

        // Batch-load users, views, likes and comments for every discussion (was N+1 per
        // discussion and per comment).
        $context = $this->loadDiscussionContext($discussions, $userId);

        foreach ($discussions as $discussion) {
            $result[] = $this->formatDiscussion($discussion, $userId, $context);
        }

        return $result;
    }

    public function createDiscussion(int $userId, int $classId, string $title, string $content): array
    {
        $created = ClassDiscussion::create([
            'owner' => $userId,
            'id_class' => $classId,
            'title' => $title,
            'content' => $this->sanitizer->sanitize($content),
        ]);

        if ($created) {
            return ['success' => true, 'message' => 'Discussion Created!'];
        }

        return ['success' => false, 'code' => 401, 'message' => 'Opps, something went wrong!'];
    }

    public function addComment(int $userId, string $commented, int $postId, string $content): array
    {
        $created = Comment::create([
            'owner' => $userId,
            'commented' => $commented,
            'id_commented' => $postId,
            'content' => $this->sanitizer->sanitize($content),
        ]);

        if ($created) {
            return ['success' => true, 'message' => 'Comment Added!'];
        }

        return ['success' => false, 'code' => 500, 'message' => 'Oops, something went wrong!'];
    }

    public function likePost(int $userId, string $postType, int $postId, string $status): array
    {
        $updated = LikePost::updateOrCreate(
            ['likeable' => $postType, 'id_likeable' => $postId, 'owner' => $userId],
            ['likeable' => $postType, 'id_likeable' => $postId, 'owner' => $userId, 'type' => $status]
        );

        if ($updated) {
            return ['success' => true, 'message' => 'Like Success!'];
        }

        return ['success' => false, 'code' => 500, 'message' => 'Oops, something went wrong!'];
    }

    public function deleteComment(int $userId, int $commentId): array
    {
        $comment = Comment::where('id_comment', $commentId)
            ->where('owner', $userId)
            ->first();

        if (!$comment) {
            return [
                'success' => false,
                'code' => 403,
                'message' => 'Forbidden: You can only delete your own comments'
            ];
        }

        if ($comment->delete()) {
            return ['success' => true, 'message' => 'Comment Deleted!'];
        }

        return ['success' => false, 'code' => 500, 'message' => 'Oops, something went wrong!'];
    }

    private function loadDiscussionContext($discussions, int $userId): array
    {
        $discussionIds = $discussions->pluck('id_class_discussion')->all();

        $comments = Comment::where('commented', 'class_discussion')
            ->whereIn('id_commented', $discussionIds)
            ->get()
            ->groupBy('id_commented');

        $commentIds = $comments->flatten(1)->pluck('id_comment')->all();

        $userIds = $discussions->pluck('owner')
            ->merge($comments->flatten(1)->pluck('owner'))
            ->filter()->unique()->values()->all();

        $users = User::whereIn('id_user', $userIds)->get()->keyBy('id_user');

        $views = DiscussionView::selectRaw('id_discussion, COUNT(*) AS total')
            ->whereIn('id_discussion', $discussionIds)
            ->groupBy('id_discussion')
            ->toBase()
            ->pluck('total', 'id_discussion');

        $viewed = DiscussionView::whereIn('id_discussion', $discussionIds)
            ->where('id_user', $userId)
            ->toBase()
            ->pluck('id_discussion')
            ->flip();

        return [
            'users' => $users,
            'comments' => $comments,
            'views' => $views,
            'viewed' => $viewed,
            'likes' => [
                'class_discussion' => $this->loadLikeData('class_discussion', $discussionIds, $userId),
                'comment' => $this->loadLikeData('comment', $commentIds, $userId),
            ],
        ];
    }

    private function formatDiscussion(ClassDiscussion $discussion, int $userId, array $context): array
    {
        $user = $context['users']->get($discussion->owner);
        $views = (int) ($context['views'][$discussion->id_class_discussion] ?? 0);
        $viewed = $context['viewed']->has($discussion->id_class_discussion);

        $likeData = $context['likes']['class_discussion'][$discussion->id_class_discussion] ?? self::emptyLikeData();
        $comments = $this->getDiscussionComments($discussion->id_class_discussion, $userId, $context);

        return [
            'user' => [
                'name' => $user->name,
                'img' => $user->avatar_original,
                'time' => $discussion->created_at,
                'is_teacher' => $user->type === 'teacher',
            ],
            'id_discuss' => $discussion->id_class_discussion,
            'title' => $discussion->title,
            'content' => $this->sanitizer->sanitize($discussion->content),
            'views' => $views,
            'viewed' => $viewed,
            'like' => $likeData['like'],
            'dislike' => $likeData['dislike'],
            'liked' => $likeData['liked'],
            'unliked' => $likeData['unliked'],
            'answer_count' => count($comments),
            'answers' => $comments,
        ];
    }

    private function getDiscussionComments(int $discussionId, int $userId, array $context): array
    {
        $comments = $context['comments']->get($discussionId, collect());

        $result = [];
        foreach ($comments as $comment) {
            $user = $context['users']->get($comment->owner);
            $likeData = $context['likes']['comment'][$comment->id_comment] ?? self::emptyLikeData();

            $result[] = [
                'user' => [
                    'name' => $user->name,
                    'img' => $user->avatar_original,
                    // ISO-8601 string like the Laravel 8 API (a raw timestamp breaks the
                    // frontend's date rendering).
                    'time' => $comment->created_at instanceof \DateTimeInterface
                        ? \Illuminate\Support\Carbon::instance($comment->created_at)->toJSON()
                        : \Illuminate\Support\Carbon::createFromTimestamp((int) $comment->created_at)->toJSON(),
                    'is_teacher' => $user->type === 'teacher',
                ],
                'id_comment' => $comment->id_comment,
                'content' => $this->sanitizer->sanitize($comment->content),
                'commented' => false,
                'like' => $likeData['like'],
                'dislike' => $likeData['dislike'],
                'liked' => $likeData['liked'],
                'unliked' => $likeData['unliked'],
            ];
        }

        return $result;
    }

    private static function emptyLikeData(): array
    {
        return ['like' => 0, 'dislike' => 0, 'liked' => false, 'unliked' => false];
    }

    /**
     * Like/dislike counters for many posts of one type in a single query.
     *
     * @return array<int, array{like:int, dislike:int, liked:bool, unliked:bool}>
     */
    private function loadLikeData(string $type, array $ids, int $userId): array
    {
        $result = [];

        if (empty($ids)) {
            return $result;
        }

        $posts = LikePost::where('likeable', $type)
            ->whereIn('id_likeable', $ids)
            ->get();

        foreach ($posts as $post) {
            $data = $result[$post->id_likeable] ?? self::emptyLikeData();

            if ($post->type === 'like') {
                $data['like']++;
                if ($post->owner === $userId) {
                    $data['liked'] = true;
                }
            } elseif ($post->type === 'dislike') {
                $data['dislike']++;
                if ($post->owner === $userId) {
                    $data['unliked'] = true;
                }
            }

            $result[$post->id_likeable] = $data;
        }

        return $result;
    }
}
