"""Build and validate HostFileForge installation and public source archives."""

import argparse
import hashlib
import json
from pathlib import Path
import posixpath
import re
from urllib.parse import unquote, urlsplit
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo


ROOT = Path(__file__).resolve().parents[1]
PROJECT = json.loads((ROOT / "lib/project.json").read_text(encoding="utf-8"))
NAME = f"{PROJECT['name']}_Release.zip"
PUBLIC_NAME = f"{PROJECT['name']}_Public_Source.zip"
RUNTIME = (
    ".htaccess", "INSTALL_FA.md", "FILE_OPERATION_GUIDE_FA.md", "UPLOAD_GUIDE_FA.md", "MEDIA_LIBRARY_GUIDE_FA.md", "api.php", "bootstrap.php", "config.example.php", "config.php",
    "CONFIGURATION_REFERENCE_FA.md", "PRODUCTION_DEPLOYMENT_GUIDE_FA.md", "HOSTFILEFORGE_COMPLETE_GUIDE_FA.md",
    "config.profiles.php", "hosting-diagnostics.php", "login.php", "logout.php", "remote-downloader.php", "worker.php",
    "optimizer.php", "OPTIMIZER_GUIDE_FA.md", "templates/optimizer-page.php", "assets/css/optimizer.css", "assets/js/optimizer.js",
    "assets/css/style.css", "assets/js/app.js", "downloadFileManager/actions.php", "downloadFileManager/bootstrap.php",
    "downloadFileManager/downloadAction.php", "downloadFileManager/downloadFileManager.php", "downloadFileManager/operations.php",
    "downloadFileManager/assets/css/style.css", "downloadFileManager/assets/css/file-manager.css", "downloadFileManager/assets/js/app.js", "downloadFileManager/assets/js/operations.js",
    "downloadFileManager/lib/functions.php", "downloadFileManager/lib/list.php",
    "downloadFileManager/lib/Operations.php", "downloadFileManager/lib/Browse.php", "downloadFileManager/lib/Batch.php", "lib/FileManagerState.php", "FILE_MANAGER_GUIDE_FA.md",
    "lib/FileOperationStore.php", "lib/FileOperationQueue.php", "lib/FileOperationBatch.php", "lib/FileOperationRunner.php", "lib/DirectoryCopyOperation.php", "lib/FileOperationPayload.php",
    "lib/DirectoryPublication.php", "lib/DirectoryNativeProcess.php", "lib/DirectoryMoveInventory.php", "lib/DirectoryMergePlan.php", "lib/DirectoryMergeWorkflow.php", "lib/DirectoryMergeExecution.php",
    "lib/UploadStore.php", "lib/UploadTransfer.php", "lib/Uploads.php", "downloadFileManager/uploads.php",
    "downloadFileManager/uploadAction.php", "downloadFileManager/assets/css/uploads.css",
    "downloadFileManager/assets/js/uploads.js", "downloadFileManager/assets/js/upload-hash.js",
    "lib/MediaFiles.php", "lib/MediaRename.php", "lib/MediaInventory.php", "lib/MediaArchive.php", "lib/MediaLibraryJobs.php",
    "downloadFileManager/library.php", "downloadFileManager/mediaAction.php", "downloadFileManager/assets/css/library.css",
    "downloadFileManager/assets/js/library.js",
    "lib/Downloader.php", "lib/HostingDiagnostics.php", "lib/HttpClient.php", "lib/LockManager.php",
    "lib/Logger.php", "lib/ProgressManager.php", "lib/StorageInitializer.php", "lib/functions.php", "ops/download.htaccess", "templates/download-page.php",
    "lib/OptimizerAnalysis.php", "lib/OptimizerBenchmark.php", "lib/OptimizerConfig.php", "lib/OptimizerMonitor.php", "lib/OptimizerReport.php", "lib/OptimizerStore.php",
    "VERSION", ".env.example", "locale.php", "lib/I18n.php", "lib/EnvironmentConfig.php",
    "locales/en.php", "locales/fa.php", "locales/javascript.php", "assets/css/i18n.css", "assets/js/i18n.js",
    "tools/setup-password.php", "docs/en/installation.md", "docs/en/configuration.md",
    "docs/fa/installation.md", "docs/fa/configuration.md",
    "LICENSE", "THIRD_PARTY_NOTICES.md", "ENV_MIGRATION_GUIDE.md",
    "lib/project.json", "lib/ProjectIdentity.php", "lib/SiteBranding.php",
    "assets/brand/hostfileforge.svg", "assets/brand/favicon.svg", "assets/js/site-branding.js",
    "dashboard.php", "lib/ApplicationShell.php", "lib/DashboardSnapshot.php", "templates/login-page.php",
    "assets/css/design-tokens.css", "assets/css/components.css", "assets/css/application-shell.css", "assets/css/tool-workspace.css", "assets/js/diagnostic-snapshot.js",
    "assets/js/preferences.js", "assets/js/application-shell.js",
    "lib/TransferConsole.php", "assets/css/transfer-console.css", "assets/js/transfer-console.js",
)
PUBLIC = (
    ".gitignore", ".gitattributes", "README.md", "README.fa.md", "CONTRIBUTING.md", "SECURITY.md",
    "CODE_OF_CONDUCT.md", "CHANGELOG.md", "ROADMAP.md", "assets/brand/mit.svg",
    ".github/workflows/ci.yml", ".github/dependabot.yml", ".github/ISSUE_TEMPLATE/bug_report.yml",
    ".github/ISSUE_TEMPLATE/feature_request.yml", ".github/PULL_REQUEST_TEMPLATE.md",
    "ops/package_release.py", "ops/directory-noreplace.c", "DESIGN.md",
)
GUIDES = ("architecture", "security", "cpanel", "user-guide", "troubleshooting", "branding", "directory-operations")
PUBLIC_TESTS = (
    "transfer.py", "browser.py", "file_manager.py", "file_manager_driver.php", "file_operations_persistent.py",
    "file_operations_driver.php", "media_library.py", "uploads.py", "hash_vectors.js", "drive.php", "fault-drive.php",
    "crash-drive.php", "initialization.py", "optimizer_web.py", "mission07.py", "mission07_browser.cjs", "branding.py",
    "directory_helper_acceptance.php", "directory_helper_container.sh", "application_shell.py", "application_shell_browser.cjs",
    "professional_file_manager_browser.cjs", "unified_transfer_browser.cjs", "media_hosting_browser.cjs", "performance_browser.cjs", "listing_profile.py",
)
SCREENSHOTS = ("login-en", "login-fa", "downloader-en", "downloader-fa", "file-manager",
               "uploads", "operations", "trash", "media-library", "optimizer", "mobile", "branding-en", "branding-fa")
PRIVATE_KEY = re.compile(rb"-----BEGIN (?:[A-Z]+ )?PRIVATE KEY-----")
LITERAL_SECRET = re.compile(rb"(?im)['\"](?:password|password_hash|api_key|token)['\"]\s*=>\s*['\"][^'\"\r\n]+['\"]")
PASSWORD_HASH = re.compile(rb"\$(?:2[aby]\$\d{2}\$[./A-Za-z0-9]{53}|argon2(?:id|i)\$v=\d+\$[^\s\"\x27]+)")
ACCESS_TOKEN = re.compile(rb"(?i)gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{40,}|AKIA[A-Z0-9]{16}")
PRIVATE_WINDOWS_PATH = re.compile(rb"(?i)[a-z]:[\\/](?:Users[\\/]|Programs[\\/])")
MARKDOWN_LINK = re.compile(r"\[[^\]\n]+\]\(<?([^\s)>]+)>?")


def sha256(data):
    return hashlib.sha256(data).hexdigest()


def inventory(public):
    members = RUNTIME + tuple(f"docs/{locale}/{guide}.md" for locale in ("en", "fa") for guide in GUIDES)
    if public:
        members += PUBLIC
        members += tuple(f"tests/{file}" for file in PUBLIC_TESTS)
        members += tuple(f"docs/screenshots/{file}.png" for file in SCREENSHOTS)
    if len(set(members)) != len(members):
        raise ValueError("duplicate package member")
    return sorted(members)


def validate_links(files):
    broken = []
    for member, data in files.items():
        if not member.endswith(".md"):
            continue
        markup = re.sub(r"(?ms)^\s*`{3}.*?^\s*`{3}[^\n]*", "", data.decode("utf-8"))
        for raw in MARKDOWN_LINK.findall(markup):
            target = urlsplit(raw)
            if target.scheme or target.netloc or not target.path:
                continue
            path = posixpath.normpath(posixpath.join(posixpath.dirname(member), unquote(target.path)))
            if path not in files:
                broken.append(f"{member} -> {path}")
    if broken:
        raise ValueError("missing relative Markdown targets:\n" + "\n".join(broken))


def build(output, manifest, public=False):
    name = PUBLIC_NAME if public else NAME
    if output.name != name:
        raise ValueError(f"archive must be named {name}")
    if output == manifest:
        raise ValueError("archive and manifest must use different paths")
    manifest.parent.mkdir(parents=True, exist_ok=True)
    if (ROOT / "VERSION").read_text(encoding="ascii").strip() != PROJECT["version"].removeprefix("v"):
        raise ValueError("VERSION does not match project metadata")
    files = {}
    for name in inventory(public):
        path = ROOT / name
        if path.is_symlink() or ROOT not in path.resolve(strict=True).parents:
            raise ValueError(f"invalid runtime member: {name}")
        contents = path.read_bytes()
        if len(contents) > 1024 * 1024 or any(pattern.search(contents) for pattern in
                                              (PRIVATE_KEY, LITERAL_SECRET, PASSWORD_HASH, ACCESS_TOKEN, PRIVATE_WINDOWS_PATH)):
            raise ValueError(f"unexpected runtime data: {name}")
        if not name.endswith(".png"):
            contents.decode("utf-8")
            if b"\r" in contents or contents.startswith(b"\xef\xbb\xbf"):
                raise ValueError(f"noncanonical text: {name}")
        files[name] = contents
    validate_links(files)
    with ZipFile(output, "x") as archive:
        for name, contents in files.items():
            info = ZipInfo(name)
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            archive.writestr(info, contents, compress_type=ZIP_DEFLATED, compresslevel=8)
    with ZipFile(output) as archive:
        if archive.testzip() is not None or archive.namelist() != list(files):
            raise ValueError("release inventory or CRC failed")
        if any(archive.read(name) != contents for name, contents in files.items()):
            raise ValueError("release content verification failed")
    info = {"archive": output.name, "version": PROJECT["version"].removeprefix("v"), "member_count": len(files),
            "bytes": output.stat().st_size, "sha256": sha256(output.read_bytes()),
            "members": {name: {"bytes": len(data), "sha256": sha256(data)} for name, data in files.items()}}
    manifest.write_text(json.dumps(info, indent=2) + "\n", encoding="utf-8")
    print(json.dumps({"archive": str(output), "bytes": info["bytes"], "sha256": info["sha256"], "members": len(files)}))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--public", action="store_true", help="build the independent public source bundle")
    parser.add_argument("--output", type=Path)
    parser.add_argument("--manifest", type=Path)
    options = parser.parse_args()
    output = options.output or ROOT / (PUBLIC_NAME if options.public else NAME)
    manifest = options.manifest or ROOT / "docs/audit" / ("PUBLIC_SOURCE_MANIFEST.json" if options.public else "RELEASE_MANIFEST.json")
    build(output.resolve(), manifest.resolve(), options.public)
