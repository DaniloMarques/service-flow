import type { Metadata } from "next";
import { Inter } from "next/font/google";

import { Providers } from "./providers";
import "./globals.css";

// Inter, weights 400, 500 and 600; self hosted by next/font at build time
const inter = Inter({
  variable: "--font-inter",
  subsets: ["latin"],
  display: "swap",
});

export const metadata: Metadata = {
  title: { default: "ServiceFlow", template: "%s | ServiceFlow" },
  description: "Gestão de ordens de serviço em campo",
  icons: { icon: "/brand/mark.svg" },
  // A private application: nothing here is for search engines
  robots: { index: false, follow: false },
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="pt-BR" className={inter.variable}>
      <body>
        <Providers>{children}</Providers>
      </body>
    </html>
  );
}
