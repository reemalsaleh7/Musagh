import ring1 from "@/assets/items/ring-1.jpg";
import ring2 from "@/assets/items/ring-2.jpg";
import bracelet1 from "@/assets/items/bracelet-1.jpg";
import bracelet2 from "@/assets/items/bracelet-2.jpg";
import necklace1 from "@/assets/items/necklace-1.jpg";
import necklace2 from "@/assets/items/necklace-2.jpg";
import earrings1 from "@/assets/items/earrings-1.jpg";
import earrings2 from "@/assets/items/earrings-2.jpg";

const PHOTOS: Record<string, string> = {
  "ring-1": ring1,
  "ring-2": ring2,
  "bracelet-1": bracelet1,
  "bracelet-2": bracelet2,
  "necklace-1": necklace1,
  "necklace-2": necklace2,
  "earrings-1": earrings1,
  "earrings-2": earrings2,
};

export function photoUrl(photo: string | null | undefined): string | null {
  if (!photo) return null;
  if (photo.startsWith("data:") || photo.startsWith("http") || photo.startsWith("/")) return photo;
  return PHOTOS[photo] ?? null;
}
