import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  // Cache Components and Partial Prefetching (enabled by the project scaffold) are off: every protected page depends on the
  // session of the request, ADR-0013 forbids a server cache of tenant data, and the access guard must run on each
  // navigation.
  cacheComponents: false,
  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
};

export default nextConfig;
