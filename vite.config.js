import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";

export default defineConfig(({ command }) => {
  if (command === "build") process.env.NODE_ENV = "production";
  return {
    plugins: [react()],
    build: {
      rolldownOptions: {
        output: {
          codeSplitting: {
            groups: [
              { name: "react-vendor", test: /node_modules[\\/]react(?:-dom|-router|-router-dom)?[\\/]/ },
              { name: "icons-vendor", test: /node_modules[\\/]lucide-react[\\/]/ },
              { name: "charts-vendor", test: /node_modules[\\/]recharts[\\/]/ },
            ],
          },
        },
      },
    },
    server: {
      port: 5173,
      proxy: {
        "/api": "http://127.0.0.1:4000",
      },
    },
  };
});
