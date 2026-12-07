<?php

namespace App\Services\Files;

/**
 * REQ-16.03 — the eighteen file capabilities, and the eight grant scopes.
 *
 * WHY A CLOSED LIST RATHER THAN A STRING
 * --------------------------------------
 * `file_permissions.capability` is a string column so the catalogue can grow
 * without a migration. That flexibility is a liability unless the valid values
 * live somewhere: a typo in a grant ("file.read" for "file.view") would insert
 * a row that the checker never consults, producing a permission that appears in
 * the UI and grants nothing — or, worse, a denial that appears to be a grant.
 *
 * The list here is the client document's own capability set. `assertKnown()`
 * rejects anything else at write time, so the database cannot accumulate
 * capabilities that do not mean anything.
 *
 * DENY BEATS ALLOW
 * ----------------
 * The requirement is explicit that an explicit Deny outranks any Allow, and that
 * a grant may not escalate a user beyond what they hold at a broader scope. Both
 * rules are implemented in FilePermissionService, but the ORDER is defined here
 * so there is one place to read it.
 */
final class FileCapability
{
    /* The eighteen capabilities from MASTER ADDENDUM §6.1. Ordered from least to
     * most destructive so a minimum-privilege default can be expressed as a
     * prefix of this list rather than a second list that could disagree. */
    public const VIEW = 'view';
    public const PREVIEW = 'preview';
    public const DOWNLOAD = 'download';
    public const UPLOAD = 'upload';
    public const EDIT_CONTENT = 'edit_content';
    public const RENAME = 'rename';
    public const MOVE = 'move';
    public const COPY = 'copy';
    public const DELETE = 'delete';
    public const RESTORE = 'restore';
    public const VERSION_VIEW = 'version_view';
    public const VERSION_RESTORE = 'version_restore';
    public const LOCK = 'lock';
    public const LOCK_FORCE = 'lock_force';
    public const SHARE = 'share';
    public const PERMISSION_MANAGE = 'permission_manage';
    public const ACTIVITY_VIEW = 'activity_view';
    public const RETENTION_MANAGE = 'retention_manage';

    /** @var list<string> */
    public const ALL = [
        self::VIEW,
        self::PREVIEW,
        self::DOWNLOAD,
        self::UPLOAD,
        self::EDIT_CONTENT,
        self::RENAME,
        self::MOVE,
        self::COPY,
        self::DELETE,
        self::RESTORE,
        self::VERSION_VIEW,
        self::VERSION_RESTORE,
        self::LOCK,
        self::LOCK_FORCE,
        self::SHARE,
        self::PERMISSION_MANAGE,
        self::ACTIVITY_VIEW,
        self::RETENTION_MANAGE,
    ];

    /**
     * Capabilities that imply another one.
     *
     * Downloading a file without being able to see it is not a meaningful state,
     * and a reader who can manage permissions but not view the node is a support
     * case nobody asked for. Implications are resolved when CHECKING, not when
     * granting, so a grant row stays exactly what was granted.
     *
     * @var array<string, list<string>>
     */
    public const IMPLIES = [
        self::PREVIEW => [self::VIEW],
        self::DOWNLOAD => [self::VIEW],
        self::EDIT_CONTENT => [self::UPLOAD, self::VIEW],
        self::UPLOAD => [self::VIEW],
        self::RENAME => [self::VIEW],
        self::MOVE => [self::VIEW],
        self::COPY => [self::VIEW],
        self::DELETE => [self::VIEW],
        self::RESTORE => [self::DELETE, self::VIEW],
        self::VERSION_VIEW => [self::VIEW],
        self::VERSION_RESTORE => [self::VERSION_VIEW, self::EDIT_CONTENT],
        self::LOCK => [self::VIEW],
        self::LOCK_FORCE => [self::LOCK],
        self::SHARE => [self::PERMISSION_MANAGE],
        self::PERMISSION_MANAGE => [self::VIEW],
        self::ACTIVITY_VIEW => [self::VIEW],
        self::RETENTION_MANAGE => [self::DELETE],
    ];

    /**
     * The eight scopes a grant may name (MASTER ADDENDUM §6.2).
     *
     * `organization` is the widest and also the only scope that can be applied to
     * a node without naming a row elsewhere, which is what makes "everyone in the
     * tenant can read the shared folder" expressible.
     */
    public const SUBJECT_TYPES = [
        'user', 'group', 'role', 'team', 'department', 'project', 'customer', 'organization',
    ];

    /** @return list<string> the capability plus everything it implies */
    public static function withImplied(string $capability): array
    {
        $out = [$capability];
        $seen = [$capability => true];

        $queue = self::IMPLIES[$capability] ?? [];
        while ($queue !== []) {
            $next = array_shift($queue);
            if (isset($seen[$next])) {
                continue;
            }
            $seen[$next] = true;
            $out[] = $next;
            foreach (self::IMPLIES[$next] ?? [] as $implied) {
                $queue[] = $implied;
            }
        }

        return $out;
    }

    public static function isKnown(string $capability): bool
    {
        return in_array($capability, self::ALL, true);
    }

    public static function isKnownSubjectType(string $type): bool
    {
        return in_array($type, self::SUBJECT_TYPES, true);
    }

    /**
     * Refuse an unknown capability rather than storing a row that does nothing.
     *
     * Throws instead of returning false because every caller is a write path, and
     * a write that silently does not mean what it says is worse than a rejection.
     */
    public static function assertKnown(string $capability): void
    {
        if (! self::isKnown($capability)) {
            throw new \InvalidArgumentException(
                "unknown file capability '{$capability}' — refusing to store a grant that would be ignored"
            );
        }
    }

    public static function assertKnownSubjectType(string $type): void
    {
        if (! self::isKnownSubjectType($type)) {
            throw new \InvalidArgumentException(
                "unknown file permission subject '{$type}'"
            );
        }
    }

    /** @return array<string, string> capability => Persian label, for the UI */
    public static function labels(): array
    {
        return [
            self::VIEW => 'مشاهده',
            self::PREVIEW => 'پیش‌نمایش',
            self::DOWNLOAD => 'دانلود',
            self::UPLOAD => 'بارگذاری',
            self::EDIT_CONTENT => 'ویرایش محتوا',
            self::RENAME => 'تغییر نام',
            self::MOVE => 'جابه‌جایی',
            self::COPY => 'کپی',
            self::DELETE => 'حذف',
            self::RESTORE => 'بازیابی',
            self::VERSION_VIEW => 'مشاهدهٔ نسخه‌ها',
            self::VERSION_RESTORE => 'بازگردانی نسخه',
            self::LOCK => 'قفل کردن',
            self::LOCK_FORCE => 'شکستن قفل',
            self::SHARE => 'اشتراک‌گذاری',
            self::PERMISSION_MANAGE => 'مدیریت مجوزها',
            self::ACTIVITY_VIEW => 'مشاهدهٔ تاریخچه',
            self::RETENTION_MANAGE => 'مدیریت نگهداری',
        ];
    }
}
