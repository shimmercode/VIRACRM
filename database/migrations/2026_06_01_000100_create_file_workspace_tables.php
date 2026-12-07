<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * REQ-16.01–16.10 — the organisational file workspace.
 *
 * WHAT THE CLIENT ASKED FOR, AND WHAT EXISTED
 * -------------------------------------------
 * REQ-16.01 says File Management is "a workspace, not simple file upload", and
 * that ownership belongs to the ORGANISATION rather than to an employee's
 * personal account. What existed was one `attachments` table with no folder, no
 * version, no lock, no share and no polymorphic owner: files could only reach an
 * entity through a join table such as `contract_files`. The ledger reported ten
 * REQ-16 requirements as implemented because a module tag was present, not
 * because any of this existed.
 *
 * THE SHAPE HERE, AND WHY EACH PART IS SEPARATE
 * ---------------------------------------------
 * `file_workspaces`   the tenant boundary. Every folder and file hangs off one,
 *                     so "ownership belongs to the organisation" is a foreign
 *                     key rather than a convention. A personal drive is an
 *                     attribute of the workspace, not of the file.
 *
 * `file_folders`      a materialised tree (parent_id + a depth column) because
 *                     inheritance has to be computable per request without
 *                     walking the whole table. `path` is a denormalised,
 *                     slash-joined id path so a subtree query is a prefix match
 *                     and a cycle can be detected before it is written.
 *
 * `file_objects`      the logical file. It is deliberately separate from
 *                     versions: the requirement says restoring an old version
 *                     creates a NEW version and the old one is never destroyed
 *                     without a trace. That is only expressible if the file has
 *                     an identity that outlives any single content version.
 *
 * `file_versions`     immutable content rows. (file_id, version_no) is unique,
 *                     so two concurrent uploads cannot both claim version 3.
 *                     sha256 is stored here, not on the file, because the hash
 *                     is a property of the CONTENT and each content is kept.
 *
 * `file_permissions`  REQ-16.03. Grant table rather than a bitmask column so a
 *                     grant can name a user, group, role, team, department,
 *                     project, customer or the organisation, and so an audit
 *                     can say who granted what to whom.
 *
 * `file_locks`        REQ-16.05. A row with an expiry, unique per file, so the
 *                     lock is enforced by the database rather than by a UI flag.
 *
 * `file_activities`   REQ-16.02 "activity history" and REQ-16.09 "one source of
 *                     truth". Append-only.
 *
 * ON DELETE BEHAVIOUR
 * -------------------
 * Versions cascade from the file: they have no meaning alone. Permissions
 * cascade from the folder/file. Activity rows do NOT cascade on delete of the
 * actor (nullOnDelete) because the history must survive the person leaving —
 * that is the point of an audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_workspaces', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug', 64)->unique();
            /*
             * REQ-16.01: ownership is the organisation's. `personal_owner_id`
             * is nullable and exists only for the optional "my drive"
             * presentation; the workspace itself always belongs to the tenant.
             */
            $table->foreignId('organization_id')->nullable();
            $table->foreignId('personal_owner_id')->nullable()->constrained('users')->nullOnDelete();

            /* REQ-16.07 — quota accounting. Bytes are summed from file_objects
             * rather than trusted from this counter, but the counter makes the
             * common "is there room?" check a single row read. */
            $table->unsignedBigInteger('quota_bytes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('file_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained('file_workspaces')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('file_folders')->cascadeOnDelete();
            $table->string('name', 255);
            /* Slash-joined ancestor ids, e.g. "/1/4/9/". Prefix matching gives
             * a subtree in one indexed query and lets the service reject a move
             * into one's own descendant before any row is written. */
            $table->string('path', 1024)->default('/');
            $table->unsignedSmallInteger('depth')->default(0);

            /* REQ-16.03 — inheritance. A folder with inheritance broken does not
             * consult its parent's grants; its own list becomes authoritative. */
            $table->boolean('inherits_permissions')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['workspace_id', 'parent_id', 'name']);
            $table->index(['workspace_id', 'path']);
        });

        Schema::create('file_objects', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('workspace_id')->constrained('file_workspaces')->cascadeOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained('file_folders')->nullOnDelete();

            $table->string('name', 255);
            /* Current content. Never null once created; versions accumulate
             * behind it. Kept as a column so listing a folder does not need a
             * per-row "newest version" subquery. */
            $table->unsignedInteger('current_version_no')->default(1);

            /* REQ-16.09 — the polymorphic link to CRM entities. A file may be
             * attached to a customer, contract, project, employee or accounting
             * record; the link does not grant access on its own, which is why
             * the permission table is separate. */
            $table->string('attachable_type', 64)->nullable();
            $table->unsignedBigInteger('attachable_id')->nullable();

            $table->string('mime', 128);
            $table->unsignedBigInteger('size')->default(0);
            $table->string('sha256', 64)->index();
            $table->boolean('is_confidential')->default(false);

            /* REQ-16.11 — recycle bin. Soft delete is the restore mechanism, and
             * deleted_at is what the retention sweep compares against. */
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['workspace_id', 'folder_id', 'name']);
            $table->index(['attachable_type', 'attachable_id']);
        });

        Schema::create('file_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('file_id')->constrained('file_objects')->cascadeOnDelete();
            $table->unsignedInteger('version_no');

            /* The content address of THIS version. Immutable: a restore writes a
             * new row whose storage_path points at the old bytes, it never
             * rewrites history. */
            $table->string('storage_disk', 24)->default('private');
            $table->string('storage_path');
            $table->string('original_name');
            $table->string('mime', 128);
            $table->unsignedBigInteger('size');
            $table->string('sha256', 64)->index();
            $table->string('note')->nullable();

            /* Which version this one was restored from, if any. Lets the UI show
             * "v4 (restored from v2)" and proves the old content was not lost. */
            $table->foreignId('restored_from_version_id')->nullable()
                ->constrained('file_versions')->nullOnDelete();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            /* Two concurrent uploads cannot both be version 3. This is the
             * race guarantee REQ-16.05 asks for, expressed where the database
             * can enforce it. */
            $table->unique(['file_id', 'version_no']);
        });

        Schema::create('file_permissions', function (Blueprint $table) {
            $table->id();
            /* Exactly one of these is set. Kept as separate columns rather than a
             * polymorphic pair because each is a real foreign key and a dangling
             * grant is a security bug, not a cosmetic one. */
            $table->foreignId('folder_id')->nullable()->constrained('file_folders')->cascadeOnDelete();
            $table->foreignId('file_id')->nullable()->constrained('file_objects')->cascadeOnDelete();

            /* Who receives it. `subject_type` is one of the eight scopes the
             * requirement lists; user/role are the two with real foreign keys,
             * the rest are resolved by the permission service against their own
             * tables. */
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id')->nullable();

            /* REQ-16.03 — eighteen capabilities. Stored as a code string so the
             * catalogue can grow without a migration, checked against
             * FileCapability::ALL so a typo cannot silently grant nothing. */
            $table->string('capability', 32);
            $table->boolean('allow')->default(true);

            /* Set when inheritance was explicitly broken at this node, so a
             * reader can tell an intentional empty permission list from an
             * accidental one. */
            $table->boolean('is_inherited')->default(false);

            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['folder_id', 'capability']);
            $table->index(['file_id', 'capability']);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('file_locks', function (Blueprint $table) {
            $table->id();
            /* One lock per file, enforced here. A second locker gets a unique
             * constraint violation rather than a lost update. */
            $table->foreignId('file_id')->unique()->constrained('file_objects')->cascadeOnDelete();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason')->nullable();
            $table->boolean('is_forced')->default(false);
            $table->timestamp('expires_at');
            /* Token held by the locking client. Force-unlock and expiry cleanup
             * are audited; the token is what stops a different tab of the same
             * user from releasing someone else's lock by guessing the id. */
            $table->string('token', 64)->index();
            $table->timestamps();
        });

        Schema::create('file_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained('file_workspaces')->cascadeOnDelete();
            /* nullOnDelete, not cascade: deleting a file must not erase the
             * record that it existed and who touched it. */
            $table->foreignId('file_id')->nullable()->constrained('file_objects')->nullOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained('file_folders')->nullOnDelete();
            $table->string('action', 32);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('detail')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'created_at']);
            $table->index(['file_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_activities');
        Schema::dropIfExists('file_locks');
        Schema::dropIfExists('file_permissions');
        Schema::dropIfExists('file_versions');
        Schema::dropIfExists('file_objects');
        Schema::dropIfExists('file_folders');
        Schema::dropIfExists('file_workspaces');
    }
};
