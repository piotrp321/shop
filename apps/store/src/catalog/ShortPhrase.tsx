/** The search without a phrase of at least 2 characters: nothing is searched. */
export function ShortPhrase() {
  return (
    <main className="mx-auto flex max-w-7xl flex-col gap-2 px-4 py-6">
      <h1 className="text-2xl font-semibold">Wyszukiwanie</h1>
      <p>Wpisz co najmniej 2 znaki.</p>
    </main>
  );
}
