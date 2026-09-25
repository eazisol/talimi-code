import { useState } from "react";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import {
  MoreHorizontal,
  Eye,
  Pencil,
  Archive,
  Trash2,
  Check,
  X,
  RotateCcw,
  UserCog,
} from "lucide-react";
import { useAppT } from "@/lib/i18n-app";

type Handler = () => void;

export interface AdminActionsMenuProps {
  onView?: Handler;
  onEdit?: Handler;
  onArchive?: Handler;
  onDelete?: Handler;
  onAccept?: Handler;
  onReject?: Handler;
  onResetUsage?: Handler;
  onImpersonate?: Handler;
  label?: string;
}

export function AdminActionsMenu({
  onView,
  onEdit,
  onArchive,
  onDelete,
  onAccept,
  onReject,
  onResetUsage,
  onImpersonate,
  label,
}: AdminActionsMenuProps) {
  const { t } = useAppT();
  const ta = t.adminActions;
  const [open, setOpen] = useState(false);
  const run = (fn?: Handler) => () => {
    setOpen(false);
    if (fn) setTimeout(fn, 0);
  };
  const hasApproval = !!(onAccept || onReject);
  return (
    <DropdownMenu open={open} onOpenChange={setOpen} modal={false}>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" size="icon" aria-label={label ?? ta.actions} type="button">
          <MoreHorizontal className="h-4 w-4" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-40 z-50">
        {onAccept && (
          <DropdownMenuItem onSelect={run(onAccept)} className="text-success focus:text-success">
            <Check className="me-2 h-4 w-4" /> {ta.accept}
          </DropdownMenuItem>
        )}
        {onReject && (
          <DropdownMenuItem
            onSelect={run(onReject)}
            className="text-destructive focus:text-destructive"
          >
            <X className="me-2 h-4 w-4" /> {ta.reject}
          </DropdownMenuItem>
        )}
        {hasApproval &&
          (onView || onEdit || onArchive || onResetUsage || onImpersonate || onDelete) && (
            <DropdownMenuSeparator />
          )}
        {onView && (
          <DropdownMenuItem onSelect={run(onView)}>
            <Eye className="me-2 h-4 w-4" /> {ta.view}
          </DropdownMenuItem>
        )}
        {onEdit && (
          <DropdownMenuItem onSelect={run(onEdit)}>
            <Pencil className="me-2 h-4 w-4" /> {ta.edit}
          </DropdownMenuItem>
        )}
        {onArchive && (
          <DropdownMenuItem onSelect={run(onArchive)}>
            <Archive className="me-2 h-4 w-4" /> {ta.archive}
          </DropdownMenuItem>
        )}
        {onImpersonate && (
          <DropdownMenuItem onSelect={run(onImpersonate)}>
            <UserCog className="me-2 h-4 w-4" /> {ta.loginAsUser}
          </DropdownMenuItem>
        )}
        {onResetUsage && (
          <DropdownMenuItem onSelect={run(onResetUsage)}>
            <RotateCcw className="me-2 h-4 w-4" /> {ta.resetUsage}
          </DropdownMenuItem>
        )}
        {(onView || onEdit || onArchive || onResetUsage || onImpersonate) && onDelete && (
          <DropdownMenuSeparator />
        )}
        {onDelete && (
          <DropdownMenuItem
            onSelect={run(onDelete)}
            className="text-destructive focus:text-destructive"
          >
            <Trash2 className="me-2 h-4 w-4" /> {ta.delete}
          </DropdownMenuItem>
        )}
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
