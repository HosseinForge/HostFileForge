# Directory operations

| Environment | Directory publication |
|---|---|
| Windows | PHP's native Windows directory rename on the same volume. |
| Linux, standard mode | PHP local directory rename with a fresh destination check, path reservations and an identity journal. |
| Linux, strict mode | The selected filesystem must support `RENAME_NOREPLACE` through effective FFI or the verified optional helper. |

The standard mode is the default and needs no FFI or process execution. Set `HOSTFILEFORGE_DIRECTORY_MODE=strict` in the private configuration to require an atomic no-replace primitive. The destination filesystem must pass an isolated probe in the publishing PHP process. A destination already observed before rename is a conflict. An external writer can race the standard mode check and create an empty directory that the OS then replaces. Select strict mode for that situation. Same-filesystem directory moves retain directory and file inodes with zero file payload copied. Bind mounts can reject a rename even when the device numbers match. Directory moves have no recursive copy/delete fallback.

Choose background execution for large same-volume moves to a new name. The Worker inventories and validates the tree in resumable slices, keeps a bounded directory cursor and digest, and renames the entire directory once. The limit for this path is 200,000 entries including the root and depth 32. The operation center reports inventoried entries, validated entries, and moved bytes. Existing paths for synchronous operations, directory copy, Trash, Restore and merge still use their bounded snapshots. A merge preview that exceeds its budget reports an incomplete state and withholds replacement authorization.

Inventory and validation can dominate runtime even when the rename itself is quick. The queue retains its journal and reservations. Linux checks parent directory fsync separately. The Windows PHP stream API does not expose a directory handle for fsync. PHP directory handles have no persistent seek cookie. The Worker replays and verifies the prefix of a partially read directory to resume safely. If the prefix cannot be read within the slice, the operation requires review.

## Recursive merge and replacement

Select a conflict policy in Copy or Move, review the server preview and confirm again to enqueue. The default `abort` rejects conflicts. `merge_overwrite` replaces matching files, `merge_skip` preserves them, `merge_newer` replaces only when the source has a strictly newer nonzero timestamp, and `merge_keep_both` reserves a distinct name. File/directory type conflicts are reported and destination-only entries remain. Ordinary Rename, Restore and ZIP extraction keep their own conflict checks.

Merge publishes each member independently, so a partially published directory can be visible. Copy builds and verifies independent staged data before publication. Move uses hard links for files and detaches the old name after verifying publication. Replacement links the verified inode into a temporary sibling before renaming that sibling over the approved file. An external writer can race the final identity check. A directory created just before a crash can have ambiguous ownership. Recovery preserves that directory for review. Cancel can leave already published entries. Replacement backup and automatic Undo are unavailable for merges.

Merged jobs keep the static plan in version-1 detail and the moving checkpoint in a separate private record. Allow active merges to finish, or resolve their recovery state, before rolling back to a build that predates this format. Back up files and state together.

## Optional Linux helper

The audited source `ops/directory-noreplace.c` is in the source package under the project MIT license. No executable ships with the app. A provider with an established administrative installation process can build and place this executable outside web roots and account-writable trees:

```sh
cc -std=c17 -O2 -Wall -Wextra -Werror -static ops/directory-noreplace.c -o hff-directory
sha256sum hff-directory
```

Ask the provider to install the reviewed binary in a canonical absolute path owned by the system administrator, with administrator-owned parent directories. The binary and all ancestors must be inaccessible for writing by the Web and Worker accounts. Use normal execute/read permissions, such as `0555` for the binary. The helper requires no special privileges. It refuses root or mismatched real/effective identities. PHP requires 64-bit Linux, POSIX UID functions, and effective `proc_open` and related process functions. The helper needs a kernel and filesystem supporting `renameat2`.

Set `HOSTFILEFORGE_DIRECTORY_MODE=strict`, `HOSTFILEFORGE_DIRECTORY_HELPER` and `HOSTFILEFORGE_DIRECTORY_HELPER_SHA256` for the actual publishing SAPI. The path is the approved absolute path and the digest is the lowercase 64-character hash from the reviewed build. Private PHP configuration can set `directory_mode`, `directory_helper` and `directory_helper_sha256`. The app uses argv without a shell, a restricted environment, discarded output and a one-second subprocess budget. A blocked kernel call can delay process reaping. An uncertain result is reconciled with journaled identities.

## Diagnostics and recovery

Run the probe with the same PHP binary, options, effective account and private settings used by the scheduler:

```sh
php hosting-diagnostics.php --probe --format=json
```

Run the small filesystem probe from the authenticated Web diagnostics page as well. Compare `directory_capability.runtime` and `directory_capability.volumes` for each SAPI. The report lists backend, actual publication result, and directory fsync without recording private paths or command lines. One SAPI's outcome does not establish support for the other. The Web admission check does not assume a capable CLI is available. If a previously accepted job cannot publish in its current SAPI, restore a verified backend before retrying. An already-published job can be reconciled by identity after restart even without the original backend.

Use the [installation and upgrade procedure](installation.md) and see [security](security.md) for private state requirements. Back up application files and private state together before an upgrade. Quiesce Web writers and Cron before rollback. Resolve pending publications before reverting and keep the latest private journal intact.
