barcode-detector v3.2.5 (MIT) + zxing-wasm v3.1.8 (MIT) + zxing-cpp (Apache-2.0)
Source: https://github.com/Sec-ant/barcode-detector  (built from npm package barcode-detector@3.2.5, dist/iife/ponyfill.js)
        https://github.com/Sec-ant/zxing-wasm  (npm package zxing-wasm@3.1.8, dist/reader/zxing_reader.wasm)
        https://github.com/zxing-cpp/zxing-cpp  (compiled into the wasm file)
License: https://github.com/Sec-ant/barcode-detector/blob/main/LICENSE
         https://github.com/Sec-ant/zxing-wasm/blob/main/LICENSE
         https://github.com/zxing-cpp/zxing-cpp/blob/master/LICENSE
Bundled locally (no CDN). The wasm file is served from this folder, not from jsDelivr.
Used by: Ticket check-in screen (camera QR scanning). The browser's native BarcodeDetector is used when it can read QR codes; this library is the fallback (for example Safari/iOS and Firefox).

Files:
  barcode-detector-ponyfill.js   Minified IIFE build, unmodified. Exposes window.BarcodeDetectionAPI.
  zxing_reader.wasm              Barcode reader (SHA-256 8451d7fe72f3d8e9ced56c7b6805e8bab88a0c218bfcd25c47c0a999e8188f3d, matches ZXING_WASM_SHA256 inside the ponyfill).
  LICENSE-*.txt                  Licence texts.

To update: npm pack barcode-detector@<version> zxing-wasm@<version>, copy dist/iife/ponyfill.js and dist/reader/zxing_reader.wasm, update this file.
Replaces jsQR (cozmo/jsQR), whose last upstream commit was in 2021.
