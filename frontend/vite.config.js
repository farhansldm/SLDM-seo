import fs from "node:fs";
import path from "node:path";
import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";

function cleanPublicHtmlAssets() {
  return {
    name: "clean-public-html-assets",
    apply: "build",
    writeBundle(options, bundle) {
      if (!options.dir) return;
      const assetsDir = path.resolve(options.dir, "assets");
      if (!fs.existsSync(assetsDir) || fs.lstatSync(assetsDir).isSymbolicLink()) return;
      for (const file of fs.readdirSync(assetsDir, { withFileTypes: true })) {
        if (!file.isFile() || !/-[\w-]{8}\.(js|css)$/.test(file.name)) continue;
        if (!Object.hasOwn(bundle, `assets/${file.name}`)) {
          fs.unlinkSync(path.join(assetsDir, file.name));
        }
      }
    },
  };
}

export default defineConfig(({ command }) => {
  if (command === "build") process.env.NODE_ENV = "production";
  const outDir = "../public_html";
  return {
    plugins: [react(), cleanPublicHtmlAssets()],
    build: {
      outDir,
      emptyOutDir: false,
      rolldownOptions: {
        output: {
          codeSplitting: {
            groups: [
              { name: "react-vendor", test: /node_modules[\\/]react(?:-dom|-router|-router-dom)?[\\/]/ },
              { name: "table-vendor", test: /node_modules[\\/]@tanstack[\\/]/ },
              { name: "icons-vendor", test: /node_modules[\\/]lucide-react[\\/]/ },
              { name: "charts-vendor", test: /node_modules[\\/]recharts[\\/]/ },
              { name: "markdown-vendor", test: /node_modules[\\/]markdown-it[\\/]/ },
            ],
          },
        },
      },
    },
    test: {
      include: ["../tests/frontend/**/*.test.js"],
    },
    server: {
      port: 5173,
      proxy: {
        "/api": "http://127.0.0.1:8000",
      },
    },
  };
});
