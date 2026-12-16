/* SPDX-License-Identifier: MIT */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <inttypes.h>
#include <linux/fs.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <sys/syscall.h>
#include <unistd.h>

enum { CONFLICT = 10, UNSUPPORTED = 11, REJECTED = 12, CROSS_VOLUME = 13, UNCERTAIN = 14 };

static int component_ok(const char *name)
{
    return *name && strcmp(name, ".") != 0 && strcmp(name, "..") != 0;
}

/* The path buffer is consumed in-place. The kernel resolves each component
   relative to a pinned directory, with no symlink following. */
static int open_parent(char *path, char **leaf)
{
    if (*path != '/') {
        return -1;
    }
    int parent = open("/", O_PATH | O_DIRECTORY | O_CLOEXEC);
    char *cursor = path + 1;
    while (parent >= 0) {
        char *component = strsep(&cursor, "/");
        if (!component_ok(component)) {
            close(parent);
            return -1;
        }
        if (!cursor) {
            *leaf = component;
            return parent;
        }
        int next = openat(parent, component, O_PATH | O_DIRECTORY | O_NOFOLLOW | O_CLOEXEC);
        close(parent);
        parent = next;
    }
    return -1;
}

static int number_matches(const char *text, uintmax_t value)
{
    if (!*text || strspn(text, "0123456789") != strlen(text)) {
        return 0;
    }
    char *end;
    errno = 0;
    uintmax_t parsed = strtoumax(text, &end, 10);
    return errno == 0 && !*end && parsed == value;
}

static int identity_matches(const struct stat *entry, const char *device, const char *inode)
{
    return S_ISDIR(entry->st_mode) && number_matches(device, (uintmax_t)entry->st_dev)
        && number_matches(inode, (uintmax_t)entry->st_ino);
}

int main(int argc, char **argv)
{
    if (argc != 9 || getuid() == 0 || getuid() != geteuid() || getgid() != getegid()) {
        return REJECTED;
    }
    char *source_name = NULL;
    char *target_name = NULL;
    int source_parent = open_parent(argv[1], &source_name);
    int target_parent = open_parent(argv[2], &target_name);
    struct stat source_dir, target_dir, source;
    if (source_parent < 0 || target_parent < 0
        || fstat(source_parent, &source_dir) < 0 || fstat(target_parent, &target_dir) < 0
        || !identity_matches(&source_dir, argv[5], argv[6]) || !identity_matches(&target_dir, argv[7], argv[8])
        || fstatat(source_parent, source_name, &source, AT_SYMLINK_NOFOLLOW) < 0
        || !identity_matches(&source, argv[3], argv[4])) {
        return REJECTED;
    }
    if (source.st_dev != target_dir.st_dev || source.st_dev != source_dir.st_dev) {
        return CROSS_VOLUME;
    }
    if (source_dir.st_ino == target_dir.st_ino && source_dir.st_dev == target_dir.st_dev
        && strcmp(source_name, target_name) == 0) {
        return REJECTED;
    }
#ifdef SYS_renameat2
    if (syscall(SYS_renameat2, source_parent, source_name, target_parent, target_name, RENAME_NOREPLACE) == 0) {
        struct stat target;
        return fstatat(target_parent, target_name, &target, AT_SYMLINK_NOFOLLOW) == 0
            && identity_matches(&target, argv[3], argv[4]) ? 0 : UNCERTAIN;
    }
    switch (errno) {
    case EEXIST: case ENOTEMPTY:
        return CONFLICT;
    case EXDEV:
        return CROSS_VOLUME;
    case ENOSYS: case EINVAL: case EOPNOTSUPP:
        return UNSUPPORTED;
    default:
        return UNCERTAIN;
    }
#else
    return UNSUPPORTED;
#endif
}
