/** A text for a search that ignores case and Unicode form: NFC, trimmed, lower case by the Polish rules. */
export const foldText = (text: string) => text.normalize("NFC").trim().toLocaleLowerCase("pl");
