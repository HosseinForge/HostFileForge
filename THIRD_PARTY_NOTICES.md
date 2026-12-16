# Third-party notices

HostFileForge's distributed runtime consists of the repository's PHP, JavaScript and CSS, system font stacks and text or Unicode symbols. The bundle does not ship PHP binaries, extensions, browsers, fonts, icon libraries, vendor JavaScript or Composer packages. The repo history alone cannot establish legal ownership of every contributed line.

| Component | Purpose and distribution |
|---|---|
| PHP, cURL, Fileinfo, FFI and ZipArchive/libzip | Host-provided runtime or optional features. Separate upstream licenses apply to the separately installed tools. |
| PHPStan | Development and CI analysis. PHAR excluded from source and installation archives. [PHPStan BSD-3-Clause license](https://github.com/phpstan/phpstan/blob/2.1.x/LICENSE) |
| Node.js, Python and Chrome | Development, local fixtures and screenshot capture. Executables are excluded. [Node.js license](https://github.com/nodejs/node/blob/main/LICENSE) · [Python license](https://docs.python.org/3/license.html) · [Chromium license](https://chromium.googlesource.com/chromium/src/+/main/LICENSE) |
| GitHub Actions checkout and setup-php | CI workflow dependencies, referenced by the workflow. [Checkout license](https://github.com/actions/checkout/blob/main/LICENSE) · [setup-php license](https://github.com/shivammathur/setup-php/blob/main/LICENSE) |

Screenshots are captured from this app with synthetic fixture data. The separate FTP migration kit and private audit materials are outside the public source inventory and license review.

The bundled HostFileForge logo, favicon and MIT badge are original static SVG assets under the project's [MIT license](LICENSE). They use no external resources.
