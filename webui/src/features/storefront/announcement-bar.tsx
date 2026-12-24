/**
 * The restaurant's announcement ("Free delivery over Rs. 1,500"), one line at the top of the menu. The text is the owner's
 * own, so it is only ever rendered as text, never as markup.
 */
export function AnnouncementBar({ text }: { text: string }) {
  const message = text.trim()
  if (!message) return null

  return (
    <div className="bg-accent px-4 py-2 text-center text-sm font-medium text-on-accent" data-testid="announcement-bar" role="status">
      {message}
    </div>
  )
}
