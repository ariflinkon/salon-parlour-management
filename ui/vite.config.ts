import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vitest/config'

// The server has no Node, so what is built here is kept in the repository and served by Laravel from public/build.
export default defineConfig({
  plugins: [react(), tailwindcss()],
  base: './',
  publicDir: false,
  build: { outDir: '../public/build', emptyOutDir: true, manifest: 'manifest.json', target: 'es2022', rollupOptions: { input: 'src/main.tsx' } },
  test: { environment: 'node' },
})
