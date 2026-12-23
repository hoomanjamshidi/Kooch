import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";

// One self-contained script and stylesheet per screen: assets/plugin.* is enqueued in wp-admin,
// assets/installer.* is copied into installer.php (includes/class-kooch-installer-file.php).
export default defineConfig(({ mode }) => ({
  plugins: [react()],
  define: { "process.env.NODE_ENV": JSON.stringify("production") },
  build: {
    outDir: "../assets",
    emptyOutDir: false,
    target: "es2020",
    cssCodeSplit: false,
    modulePreload: false,
    rollupOptions: {
      input: `src/${mode}.tsx`,
      output: { format: "iife", entryFileNames: `${mode}.js`, assetFileNames: `${mode}[extname]`, inlineDynamicImports: true },
    },
  },
}));
