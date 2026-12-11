import { cn } from "@/lib/utils";
import { photoAttributes } from "./home-images";

/**
 * The photo of a department (the 3:4 crop of `marketing-images.ts`), lazy and a decoration (`alt=""`: the name of the
 * department is the text of the link). Without a photo it is an empty box of the product background, so the layout
 * stays.
 */
export function DepartmentPhoto({ imageId, sizes, className }: { imageId: string | undefined; sizes: string; className?: string }) {
  if (imageId === undefined) return <span aria-hidden="true" className={cn("block bg-product", className)} />;
  const photo = photoAttributes(imageId, "tile");
  return (
    <img
      src={photo.src}
      srcSet={photo.srcSet}
      sizes={sizes}
      width={photo.width}
      height={photo.height}
      alt=""
      loading="lazy"
      decoding="async"
      className={cn("object-cover", className)}
    />
  );
}
