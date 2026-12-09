
<?php

/*
|--------------------------------------------------------------------------
| SoundTube - Video Data Loader
|--------------------------------------------------------------------------
| Loads videos, categories, uploader profiles, likes and saves from MySQL.
|--------------------------------------------------------------------------
*/

if (!isset($pdo) || !($pdo instanceof PDO)) {
    require_once __DIR__ . '/db.php';
}

$videos = [];
$categories = [];
$videoDbError = false;

try {

    /*
    |--------------------------------------------------------------------------
    | LOAD VIDEOS + UPLOADER PROFILES
    |--------------------------------------------------------------------------
    */

    $sql = "
        SELECT
            v.id,
            v.file,
            v.original_name,
            v.caption,
            v.thumbnail,
            v.category_name,
            v.subcategory_name,
            v.duration,
            v.likes_count,
            v.views_count,
            v.uploader_id,
            v.uploader_username,
            v.date_label,
            u.username AS account_username,
            u.profile_image AS uploader_profile_image
        FROM videos v
        LEFT JOIN users u
            ON u.id = v.uploader_id
        ORDER BY
            COALESCE(v.published_at, v.created_at) DESC,
            v.created_at DESC
    ";

    $stmt = $pdo->query($sql);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

        $accountUsername = trim(
            (string)($row['account_username'] ?? '')
        );

        $storedUsername = trim(
            (string)($row['uploader_username'] ?? '')
        );

        $username = $accountUsername !== ''
            ? $accountUsername
            : $storedUsername;

        $videos[] = [
            'id' => (string)$row['id'],
            'file' => (string)$row['file'],
            'name' => (string)($row['original_name'] ?? ''),
            'caption' => (string)($row['caption'] ?? ''),
            'thumbnail' => (string)($row['thumbnail'] ?? ''),
            'category' => (string)($row['category_name'] ?? ''),
            'subcategory' => (string)($row['subcategory_name'] ?? ''),
            'duration' => (int)($row['duration'] ?? 0),
            'likes' => (int)($row['likes_count'] ?? 0),
            'views' => (int)($row['views_count'] ?? 0),

            // Username used by existing pages
            'uploader' => $username,

            // Original uploader username from videos table
            'uploader_username' => $storedUsername,

            // Profile information from users table
            'uploader_id' => (int)($row['uploader_id'] ?? 0),
            'uploader_profile_image' => (string)(
                $row['uploader_profile_image'] ?? ''
            ),

            'date' => (string)($row['date_label'] ?? '')
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | LOAD CATEGORIES
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->query("
        SELECT
            id,
            name,
            parent_id,
            cover_path,
            sort_order
        FROM categories
        ORDER BY sort_order ASC, id ASC
    ");

    $categoryRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $buildTree = function ($parentId = null) use (
        &$buildTree,
        $categoryRows
    ) {

        $tree = [];

        foreach ($categoryRows as $row) {

            $rowParentId = $row['parent_id'] === null
                ? null
                : (int)$row['parent_id'];

            if ($rowParentId !== $parentId) {
                continue;
            }

            $name = trim((string)$row['name']);

            if ($name === '') {
                continue;
            }

            // Do not show Uncategorized as a category card
            if (
                $parentId === null &&
                strtolower($name) === 'uncategorized'
            ) {
                continue;
            }

            $categoryId = (int)$row['id'];

            $tree[$name] = [
                'cover' => (string)($row['cover_path'] ?? ''),
                'children' => $buildTree($categoryId)
            ];
        }

        return $tree;
    };

    $categories = $buildTree(null);

} catch (Throwable $e) {

    $videoDbError = true;

    $videos = [];
    $categories = [];

    error_log(
        '[Soundtube Video DB] ' . $e->getMessage()
    );
}

/*
|--------------------------------------------------------------------------
| LOAD USER VIDEO LIKES AND SAVES
|--------------------------------------------------------------------------
*/

if (
    isset($currentUser) &&
    is_array($currentUser) &&
    !empty($currentUser['id'])
) {

    try {

        $userId = (int)$currentUser['id'];

        $videoFiles = [];
        $videoIds = [];

        foreach ($videos as $video) {

            if (empty($video['file'])) {
                continue;
            }

            $file = (string)$video['file'];

            $videoFiles[$file] = $file;

            if (!empty($video['id'])) {
                $videoIds[(string)$video['id']] = $file;
            }
        }

        $liked = [];
        $saved = [];

        // Liked videos
        $stmt = $pdo->prepare("
            SELECT video_ref, video_id
            FROM user_video_likes
            WHERE user_id = ?
        ");

        $stmt->execute([$userId]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

            $videoId = (string)($row['video_id'] ?? '');
            $videoRef = (string)($row['video_ref'] ?? '');

            $file = $videoIds[$videoId]
                ?? $videoFiles[$videoRef]
                ?? null;

            if ($file !== null) {
                $liked[] = $file;
            }
        }

        // Saved videos
        $stmt = $pdo->prepare("
            SELECT video_ref, video_id
            FROM user_video_saves
            WHERE user_id = ?
        ");

        $stmt->execute([$userId]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

            $videoId = (string)($row['video_id'] ?? '');
            $videoRef = (string)($row['video_ref'] ?? '');

            $file = $videoIds[$videoId]
                ?? $videoFiles[$videoRef]
                ?? null;

            if ($file !== null) {
                $saved[] = $file;
            }
        }

        $currentUser['liked_videos'] = array_values(
            array_unique($liked)
        );

        $currentUser['saved_videos'] = array_values(
            array_unique($saved)
        );

    } catch (Throwable $e) {

        error_log(
            '[Soundtube Video Relations] ' . $e->getMessage()
        );
    }
}

/*
|--------------------------------------------------------------------------
| VIDEO ACTION CSRF TOKEN
|--------------------------------------------------------------------------
*/

$videoActionCsrf = '';

if (
    isset($currentUser) &&
    is_array($currentUser) &&
    !empty($currentUser['id'])
) {

    if (empty($_SESSION['csrf_video_actions'])) {
        $_SESSION['csrf_video_actions'] = bin2hex(
            random_bytes(32)
        );
    }

    $videoActionCsrf = $_SESSION['csrf_video_actions'];
}
