# Malware noise fixtures

Read these gzip files as bytes only. Never include them as PHP. The hashes below cover the original bytes after decompression.

* [WordPress 6.8.3 German network admin](https://downloads.wordpress.org/translation/core/6.8.3/de_DE.zip) from the WordPress.org language pack (GPL). SHA-256 `59c3961904c1a4bedad9f81a731d1a51b1fa14c4169a41f5d7b92483175a86b8`.
* [WooCommerce 9.9.5 Polish](https://downloads.wordpress.org/translation/plugin/woocommerce/9.9.5/pl_PL.zip) from the WordPress.org language pack (GPL). SHA-256 `adc6e71917868efca7b5ea553f2fe7b261106cf3e53239bbdec26c14771cb675`.
* [dompdf v0.8.6](https://github.com/dompdf/dompdf/tree/v0.8.6/lib/fonts) font caches generated with PHP 8.4 by Cpdf::openFont from the bundled DejaVu 2.37 metrics in Unicode mode. DejaVuSansMono-Oblique uses compression, SHA-256 `d9550cb9a1b9533cc0d42b47e6a8d77ecced7504d6aa60dfea34f3328688a63a`. DejaVuSans uses an uncompressed map, SHA-256 `d5087de5511c828ab1110cb8d3cce726711a489fccfb3d585013ae26d34cf237`. See [the font license](font-license.txt).

* [Lato](https://github.com/google/fonts/tree/main/ofl/lato) with dompdf 1.2.2 and [Amiri](https://github.com/google/fonts/tree/main/ofl/amiri) with dompdf 0.8.3 cover version punctuation and an empty glyph-name table. PHP FontLib generated UFM data from the regular TTFs, then Cpdf::openFont wrote compressed caches. Their hashes are `5f67c21d9f4555c87dfecd7f2ccffbfbe0b1419b4419417b344cb9b4447354ab` and `4804d3db8092a9059d9f2774fddd11df3adf6b18c4e4abc6babf7297a3af0718` respectively. See the accompanying OFL notices.

The long quoted Base64 signature matched the font files in the WP-HASHES and fallback sets. The translations had no signature hits. The client test deliberately uses a translation header as a test signature so a passing result requires actual suppression.

`rules.json` is the unmodified output of AptoWeb's `NoiseRulesPublishCommand::rules()` encoded as JSON. Refresh it when changing the published matchers. Tests sign it with an ephemeral test key.
