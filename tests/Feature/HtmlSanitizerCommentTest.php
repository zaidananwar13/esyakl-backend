<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Security\UserHtmlSanitizer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HtmlSanitizerCommentTest extends TestCase
{
    use DatabaseTransactions;

    private static int $ipSequence = 1;

    private User $student;
    private int $classId;
    private int $blogId;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('bahasa')->insertOrIgnore([
            'id_bahasa' => 1,
            'bahasa' => 'Bahasa Indonesia',
        ]);

        $now = time();
        $userId = DB::table('user')->insertGetId([
            'id_bahasa' => 1,
            'name' => 'Student Sanitizer',
            'email' => 'sanitizer.student.' . uniqid() . '@mail.test',
            'password' => Hash::make('Secret123!'),
            'email_verified_at' => $now,
            'api_token' => hash('sha256', Str::random(40)),
            'type' => 'student',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_user');
        $this->student = User::findOrFail($userId);

        $levelId = DB::table('class_level')->value('id_class_level');
        if ($levelId === null) {
            $levelId = DB::table('class_level')->insertGetId([
                'level' => 'Beginner',
                'created_at' => $now,
                'updated_at' => $now,
            ], 'id_class_level');
        }

        $this->classId = DB::table('class')->insertGetId([
            'id_class_level' => $levelId,
            'id_bahasa' => 1,
            'owner' => $this->student->id_user,
            'title' => 'Sanitizer Test Class',
            'thumb' => 'thumb.png',
            'image' => 'image.png',
            'desc' => 'Class desc',
            'type' => 'free',
            'price' => '0',
            'status' => 'publish',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_class');

        $this->blogId = DB::table('blog')->insertGetId([
            'owner' => $this->student->id_user,
            'id_bahasa' => 1,
            'image' => 'blog.png',
            'title' => 'Teacher Blog Post',
            'content' => '<div class="blog-body"><img src="https://cdn.arabic-go.com/cover.png" alt="cover"><p>Admin body</p></div>',
            'category' => 'General',
            'status' => 'publish',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_blog');
    }

    private function nextIp(): array
    {
        $seq = self::$ipSequence++;

        return [
            'REMOTE_ADDR' => sprintf('10.20.%d.%d', intdiv($seq, 250), ($seq % 250) + 1),
        ];
    }

    #[Test]
    public function sanitizer_strips_dangerous_tags_and_attributes_while_preserving_ckeditor_formatting(): void
    {
        $sanitizer = new UserHtmlSanitizer();

        // Script & style content must disappear completely (not appear as text).
        $this->assertSame('<p>hello</p>', $sanitizer->sanitize('<script>alert(1)</script><p>hello</p>'));
        $this->assertSame('<p>hello</p>', $sanitizer->sanitize('<style>body{display:none}</style><p>hello</p>'));
        $this->assertSame('', $sanitizer->sanitize('<img src=x onerror=alert(localStorage.getItem("token"))>'));
        $this->assertSame('', $sanitizer->sanitize('<svg onload=alert(1)></svg>'));
        $this->assertSame('', $sanitizer->sanitize('<iframe src="https://evil.test"></iframe>'));
        $this->assertSame('', $sanitizer->sanitize('<object data="x"></object><embed src="x"><form><input type="text"></form>'));

        // Event handlers, style, class, id are dropped.
        $this->assertSame('<p>clicked</p>', $sanitizer->sanitize('<p onclick="alert(1)" style="color:red" class="x" id="y">clicked</p>'));

        // javascript: link scheme is stripped while keeping link text.
        $jsLink = $sanitizer->sanitize('<a href="javascript:alert(1)" onclick="alert(2)">x</a>');
        $this->assertStringNotContainsString('javascript:', $jsLink);
        $this->assertStringNotContainsString('onclick', $jsLink);
        $this->assertStringNotContainsString('href', $jsLink);
        $this->assertStringContainsString('>x</a>', $jsLink);

        // Normal CKEditor formatting survives and <a> gets forced rel.
        $ckeditorHtml = '<p><strong>a</strong> <a href="https://x.y" class="btn" style="color:blue">l</a></p><ul><li>i</li></ul>'
            . '<h2>H2</h2><h3>H3</h3><h4>H4</h4><blockquote><p>q</p></blockquote><pre><code>c</code></pre>'
            . '<ol><li><em>e</em> <u>u</u> <s>s</s> <br><b>b</b> <i>i</i></li></ol>';
        $sanitized = $sanitizer->sanitize($ckeditorHtml);

        $this->assertStringContainsString('<strong>a</strong>', $sanitized);
        $this->assertStringContainsString('<a href="https://x.y" rel="noopener noreferrer nofollow">l</a>', $sanitized);
        $this->assertStringContainsString('<ul><li>i</li></ul>', $sanitized);
        $this->assertStringContainsString('<h2>H2</h2><h3>H3</h3><h4>H4</h4>', $sanitized);
        $this->assertStringContainsString('<blockquote><p>q</p></blockquote>', $sanitized);
        $this->assertStringContainsString('<pre><code>c</code></pre>', $sanitized);
        $this->assertStringNotContainsString('class=', $sanitized);
        $this->assertStringNotContainsString('style=', $sanitized);
    }

    #[Test]
    public function comment_endpoint_sanitizes_xss_payloads_and_preserves_safe_ckeditor_html(): void
    {
        $response = $this->withServerVariables($this->nextIp())
            ->postJson('/comment', [
                'api_token' => $this->student->api_token,
                'commented' => 'blog',
                'post_id' => $this->blogId,
                'content' => '<script>alert(1)</script><img src=x onerror=alert(1)><svg onload=alert(1)>'
                    . '<p onclick="alert(1)"><strong>a</strong> <a href="https://x.y">l</a> <a href="javascript:alert(1)">bad</a></p>'
                    . '<ul><li>i</li></ul>',
            ]);

        $response->assertStatus(200)
            ->assertJson(['code' => 200, 'message' => 'Comment Added!']);

        $stored = DB::table('comment')
            ->where('commented', 'blog')
            ->where('id_commented', $this->blogId)
            ->orderByDesc('id_comment')
            ->value('content');

        $this->assertNotNull($stored);
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertStringNotContainsString('alert(1)', $stored);
        $this->assertStringNotContainsString('<img', $stored);
        $this->assertStringNotContainsString('<svg', $stored);
        $this->assertStringNotContainsString('onclick', $stored);
        $this->assertStringNotContainsString('javascript:', $stored);
        $this->assertStringContainsString('<strong>a</strong>', $stored);
        $this->assertStringContainsString('<a href="https://x.y" rel="noopener noreferrer nofollow">l</a>', $stored);
        $this->assertStringContainsString('<ul><li>i</li></ul>', $stored);
    }

    #[Test]
    public function comment_and_discussion_that_become_empty_after_sanitization_are_rejected_like_empty_content(): void
    {
        $baselineEmpty = $this->withServerVariables($this->nextIp())
            ->postJson('/comment', [
                'api_token' => $this->student->api_token,
                'commented' => 'blog',
                'post_id' => $this->blogId,
                'content' => '',
            ]);

        $baselineEmpty->assertStatus(422);

        $payloads = [
            '<img src=x onerror=alert(localStorage.getItem("token"))>',
            '<script>alert(1)</script>',
            '<svg onload=alert(1)>',
            '<p>&nbsp;   </p>',
        ];

        foreach ($payloads as $payload) {
            $commentResponse = $this->withServerVariables($this->nextIp())
                ->postJson('/comment', [
                    'api_token' => $this->student->api_token,
                    'commented' => 'blog',
                    'post_id' => $this->blogId,
                    'content' => $payload,
                ]);

            $commentResponse->assertStatus($baselineEmpty->getStatusCode());
            $this->assertSame($baselineEmpty->json(), $commentResponse->json());

            $discussionResponse = $this->withServerVariables($this->nextIp())
                ->postJson('/discussion/create', [
                    'api_token' => $this->student->api_token,
                    'class' => $this->classId,
                    'title' => 'XSS title',
                    'content' => $payload,
                ]);

            $discussionResponse->assertStatus(422);
            $this->assertSame(422, $discussionResponse->json('code'));
            $this->assertSame($baselineEmpty->json('message'), $discussionResponse->json('message'));
        }
    }

    #[Test]
    public function discussion_create_sanitizes_stored_content(): void
    {
        $response = $this->withServerVariables($this->nextIp())
            ->postJson('/discussion/create', [
                'api_token' => $this->student->api_token,
                'class' => $this->classId,
                'title' => 'Valid discussion',
                'content' => '<script>alert(1)</script><p onclick="alert(1)">Pertanyaan <strong>nahwu</strong></p>',
            ]);

        $response->assertStatus(200)
            ->assertJson(['code' => 200, 'message' => 'Discussion Created!']);

        $stored = DB::table('class_discussion')
            ->where('id_class', $this->classId)
            ->orderByDesc('id_class_discussion')
            ->value('content');

        $this->assertSame('<p>Pertanyaan <strong>nahwu</strong></p>', $stored);
    }

    #[Test]
    public function already_stored_malicious_content_is_sanitized_on_read_while_blog_body_remains_untouched(): void
    {
        $now = time();

        // Pre-existing malicious blog comment in DB (bypassing write sanitization).
        DB::table('comment')->insert([
            'owner' => $this->student->id_user,
            'commented' => 'blog',
            'id_commented' => $this->blogId,
            'content' => '<img src=x onerror=alert(localStorage.getItem("token"))><p onclick=alert(1)>Legacy comment</p><script>alert(2)</script>',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Pre-existing malicious discussion and discussion answer in DB.
        $discussionId = DB::table('class_discussion')->insertGetId([
            'id_class' => $this->classId,
            'owner' => $this->student->id_user,
            'title' => 'Legacy XSS discussion',
            'content' => '<svg onload=alert(1)><p>Legacy discussion</p><a href="javascript:alert(1)">bad</a>',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_class_discussion');

        DB::table('comment')->insert([
            'owner' => $this->student->id_user,
            'commented' => 'class_discussion',
            'id_commented' => $discussionId,
            'content' => '<script>alert(3)</script><p style="position:fixed">Legacy answer</p>',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Blog read path sanitizes comments but preserves teacher/admin blog body.
        $blogResponse = $this->withServerVariables($this->nextIp())
            ->getJson('/blog/' . $this->blogId);

        $blogResponse->assertStatus(200);
        $blogData = $blogResponse->json('data');
        $this->assertStringContainsString('<img src="https://cdn.arabic-go.com/cover.png" alt="cover">', $blogData['content']);
        $this->assertCount(1, $blogData['comments']);
        $this->assertSame('<p>Legacy comment</p>', $blogData['comments'][0]['content']);

        // Discussion read path sanitizes both discussion content and answer comments.
        $discussResponse = $this->withServerVariables($this->nextIp())
            ->getJson('/class/' . $this->classId . '/discussion?api_token=' . $this->student->api_token);

        $discussResponse->assertStatus(200);
        $discussions = $discussResponse->json('data');
        $this->assertCount(1, $discussions);
        $this->assertStringNotContainsString('<svg', $discussions[0]['content']);
        $this->assertStringNotContainsString('javascript:', $discussions[0]['content']);
        $this->assertStringContainsString('<p>Legacy discussion</p>', $discussions[0]['content']);
        $this->assertCount(1, $discussions[0]['answers']);
        $this->assertSame('<p>Legacy answer</p>', $discussions[0]['answers'][0]['content']);
    }
}
