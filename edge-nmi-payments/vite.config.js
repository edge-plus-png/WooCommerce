import { defineConfig } from "vite";

export default defineConfig({
  build: {
    outDir: "assets/dist",
    emptyOutDir: true,
    rollupOptions: {
      input: "assets/src/checkout/index.js",
      output: {
        entryFileNames: "checkout.js",
        format: "iife",
      },
    },
  },
});