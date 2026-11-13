import ivory from "@/assets/brand/musagh-logo_ivory.png.asset.json";
import burgundy from "@/assets/brand/musagh-logo_burgundy.png.asset.json";
import symIvory from "@/assets/brand/musagh-symbol_ivory.png.asset.json";
import symBurgundy from "@/assets/brand/musagh-symbol_burgundy.png.asset.json";
import { cn } from "@/lib/utils";

/** The Musagh logo, tightly cropped from the brand file. `tone` is the logo colour. */
export function Logo({
  tone = "ivory",
  symbolOnly = false,
  className,
}: {
  tone?: "ivory" | "burgundy";
  symbolOnly?: boolean;
  className?: string;
}) {
  const src = symbolOnly ? (tone === "ivory" ? symIvory : symBurgundy) : tone === "ivory" ? ivory : burgundy;
  return (
    <img
      src={src.url}
      alt="مُصاغ MUSAGH"
      className={cn("block select-none object-contain", symbolOnly ? "aspect-square" : "aspect-[1300/420]", className)}
      draggable={false}
    />
  );
}
