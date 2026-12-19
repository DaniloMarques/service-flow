import { Brand } from "@/shared/patterns";

// Entry screens (wireframes section 4): the brand at 32 px above a card of 400 px, on the canvas color.
export default function PublicLayout({
  children,
}: {
  children: React.ReactNode;
}) {
  return (
    <main className="mx-auto flex min-h-dvh w-full max-w-100 flex-col items-center gap-6 px-4 pt-[10vh] pb-10 sm:px-0">
      <Brand size={32} />
      {children}
    </main>
  );
}
