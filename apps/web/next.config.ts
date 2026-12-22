import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  // Cache Components and Partial Prefetching (enabled by the project scaffold) are off: every protected page depends on the
  // session of the request, ADR-0013 forbids a server cache of tenant data, and the access guard must run on each
  // navigation.
  cacheComponents: false,
  // No framework banner in responses
  poweredByHeader: false,
  // The development server logs each request with its URL: pages whose path carries a one time token are not logged
  // (BR-SEC-04), nor is the login page that carries the way back in `?next=`, which holds the whole URL the user
  // wanted, search term included. `next start` does not log requests at all.
  logging: {
    incomingRequests: {
      ignore: [/\/(?:reset-password|invite|invitations)\//, /[?&]next=/],
    },
  },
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
