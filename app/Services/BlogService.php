<?php

namespace App\Services;

use App\Helpers\MediaHelper;
use App\Models\Blog;
use App\Models\BlogLike;
use App\Models\Comment;
use App\Models\LikePost;
use App\Models\User;
use App\Services\Security\UserHtmlSanitizer;
use Illuminate\Support\Carbon;

class BlogService
{
    private UserHtmlSanitizer $sanitizer;

    public function __construct(?UserHtmlSanitizer $sanitizer = null)
    {
        $this->sanitizer = $sanitizer ?? new UserHtmlSanitizer();
    }
    public function getAllBlogs(?int $userId = null): array
    {
        $blogs = Blog::all();
        $result = [];

        if ($blogs->isEmpty()) {
            return $result;
        }

        // Like counters for every blog in 1-2 queries (was 1-2 queries per blog).
        $likeContext = $this->loadBlogLikes($blogs->pluck('id_blog')->all(), $userId);

        foreach ($blogs as $blog) {
            $result[] = $this->formatBlog($blog, $userId, $likeContext);
        }

        return $result;
    }

    public function getBlogById(int $blogId, ?int $userId = null): ?array
    {
        $blog = Blog::where('id_blog', $blogId)->first();

        if (!$blog) {
            return null;
        }

        $data = $this->formatBlog($blog, $userId);
        $data['comments'] = $this->getBlogComments($blogId, $userId);

        return $data;
    }

    public function likeBlog(int $blogId, int $userId): array
    {
        $existing = BlogLike::where('id_blog', $blogId)
            ->where('id_user', $userId)
            ->first();

        if ($existing) {
            return [
                'success' => false,
                'code' => 406,
                'message' => 'Not acceptable'
            ];
        }

        $like = new BlogLike();
        $like->id_user = $userId;
        $like->id_blog = $blogId;
        $like->save();

        return [
            'success' => true,
            'code' => 200,
            'message' => 'Success'
        ];
    }

    public function getCategories(): array
    {
        return Blog::select('category')->distinct()->get()->toArray();
    }

    private function loadBlogLikes(array $blogIds, ?int $userId): array
    {
        $counts = LikePost::selectRaw('id_likeable, COUNT(*) AS total')
            ->where('likeable', 'blog')
            ->where('type', 'like')
            ->whereIn('id_likeable', $blogIds)
            ->groupBy('id_likeable')
            ->toBase()
            ->pluck('total', 'id_likeable');

        $liked = collect();
        if ($userId) {
            $liked = LikePost::whereIn('id_likeable', $blogIds)
                ->where('likeable', 'blog')
                ->where('type', 'like')
                ->where('owner', $userId)
                ->toBase()
                ->pluck('id_likeable')
                ->flip();
        }

        return ['counts' => $counts, 'liked' => $liked];
    }

    private function formatBlog(Blog $blog, ?int $userId = null, ?array $likeContext = null): array
    {
        $likeContext ??= $this->loadBlogLikes([$blog->id_blog], $userId);

        $likesCount = (int) ($likeContext['counts'][$blog->id_blog] ?? 0);
        $liked = $userId ? $likeContext['liked']->has($blog->id_blog) : false;

        // Keep every field the old (Laravel 8) API returned: the frontend may rely on
        // id_bahasa (language filter), status and owner.
        return [
            'id_blog' => $blog->id_blog,
            'id_bahasa' => $blog->id_bahasa,
            'owner' => $blog->owner,
            'status' => $blog->status,
            'title' => $blog->title,
            'content' => $blog->content,
            'category' => $blog->category,
            'image' => MediaHelper::getMediaUrl($blog->image),
            'likes' => $likesCount,
            'liked' => $liked,
            'posted_at' => Carbon::createFromTimestamp(Carbon::parse($blog->created_at)->format('U'), config('app.timezone'))->format('d M Y'),
        ];
    }

    private function getBlogComments(int $blogId, ?int $userId = null): array
    {
        $comments = Comment::select('id_comment as id', 'owner', 'content', 'created_at as time')
            ->where('commented', 'blog')
            ->where('id_commented', $blogId)
            ->get();

        // All commenters in one query (was one per comment).
        $users = $comments->isEmpty() ? collect() : User::whereIn(
            'id_user',
            $comments->pluck('owner')->filter()->unique()->values()->all()
        )->get()->keyBy('id_user');

        $result = [];
        foreach ($comments as $comment) {
            $user = $users->get($comment->owner);

            $result[] = [
                'user' => [
                    'name' => $user->name,
                    'img' => $user->avatar_original,
                    'time' => Carbon::createFromTimestamp($comment->time, config('app.timezone'))->format('Y F d | H:m:s'),
                ],
                'id_comment' => $comment->id,
                'is_commented' => $userId ? ($user->id_user == $userId) : false,
                'content' => $this->sanitizer->sanitize($comment->content),
            ];
        }

        return $result;
    }
}
