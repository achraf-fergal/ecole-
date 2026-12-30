const DARIJA_WORDS = new Set([
  "ch7al", "chhal", "bchhal", "bsh7al", "wach", "wash", "wesh",
  "wa9tach", "waqtach", "w9tach", "fash", "fin", "fayn", "kifach",
  "kidayr", "bghit", "bghiti", "bghina", "bghaw", "3afak", "afak",
  "3lach", "lach", "imta", "mta", "daba", "ghdda", "lyoum", "lyum",
  "zwin", "mzyan", "mzyana", "bzaaf", "bzaf", "chno", "achno",
  "ashno", "chkon", "shkon", "wa9ila", "ma3lich", "safi", "3ndi",
  "salam", "salam3likom", "salam3alaykom", "slm",
  "3ndna", "kayn", "kayna", "kayen", "s3a", "sa3a", "wa9t",
]);

const FRENCH_WORDS = new Set([
  "bonjour", "bonsoir", "merci", "cours", "prix", "tarif", "tarifs",
  "horaire", "horaires", "inscription", "inscrire", "niveau", "formation",
  "duree", "combien", "quand", "quel", "quelle", "quels", "quelles",
  "voudrais", "cherche", "comment", "etudier", "qui", "êtes", "etes", "rôle", "role",
]);

const ENGLISH_WORDS = new Set([
  "hello", "hi", "thanks", "thank", "what", "how", "price", "prices",
  "cost", "course", "courses", "schedule", "schedules", "when", "where",
  "please", "tell", "about", "does", "have", "which", "available",
  "registration", "register", "want", "need", "who", "name", "role",
]);

export function detectAssistantLocale(
  message,
  fallback = "en",
) {
  if (/[\u0600-\u06FF]/u.test(message)) return "ar";

  const tokens = message.toLocaleLowerCase().match(/[\p{L}\p{N}]+/gu) ?? [];
  if (tokens.some((token) => DARIJA_WORDS.has(token))) return "ar";

  const french = tokens.filter((token) => FRENCH_WORDS.has(token)).length;
  const english = tokens.filter((token) => ENGLISH_WORDS.has(token)).length;

  if (french > english && french > 0) return "fr";
  if (english > french && english > 0) return "en";

  return fallback;
}
