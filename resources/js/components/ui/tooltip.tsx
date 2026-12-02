import * as React from "react"
import { flushSync } from "react-dom"
import { cn } from "@/lib/utils"
import { Slot, Tooltip as TooltipPrimitive } from "radix-ui"
import type { SiteState } from "@/types/monitoring"

/**
 * Tooltips hold no interactive content, so they are not hoverable: Radix's grace area towards a hoverable tooltip marks
 * the pointer "in transit" and blocks the adjacent trigger, which left the previous tooltip showing.
 */
function TooltipProvider({
  delayDuration = 0,
  disableHoverableContent = true,
  ...props
}: React.ComponentProps<typeof TooltipPrimitive.Provider>) {
  return (
    <TooltipPrimitive.Provider
      data-slot="tooltip-provider"
      delayDuration={delayDuration}
      disableHoverableContent={disableHoverableContent}
      {...props}
    />
  )
}

/** The trigger handlers Radix opens and closes the tooltip with. */
type RadixTriggerHandlers = Pick<
  React.ComponentProps<"button">,
  "onPointerMove" | "onPointerLeave" | "onPointerDown" | "onFocus" | "onBlur" | "onClick"
>

type Replay = (handlers: RadixTriggerHandlers) => void

type LazyTooltip = {
  rootProps: Omit<React.ComponentProps<typeof TooltipPrimitive.Root>, "children">
  mounted: boolean
  trigger: React.RefObject<HTMLElement | null>
  /** Radix's trigger ref while Radix is mounted: it follows every element the trigger renders. */
  radixRef: React.RefObject<React.Ref<HTMLElement> | undefined>
  radixHandlers: React.RefObject<RadixTriggerHandlers | null>
  /** The events that arrived before Radix mounted, replayed into its handlers in order once they exist. */
  pending: React.RefObject<Replay[]>
  activate: (replay: Replay) => void
  radixTrigger: { state: string; describedBy?: string }
  setRadixTrigger: (attributes: { state: string; describedBy?: string }) => void
}

function assignRef<T>(ref: React.Ref<T> | undefined, node: T | null) {
  if (typeof ref === "function") {
    ref(node)
  } else if (ref) {
    ref.current = node
  }
}

const LazyTooltipContext = React.createContext<LazyTooltip | null>(null)

function useLazyTooltip(component: string): LazyTooltip {
  const tooltip = React.useContext(LazyTooltipContext)
  if (tooltip === null) {
    throw new Error(`${component} must be used within Tooltip`)
  }
  return tooltip
}

/**
 * Mounts Radix lazily: a list page holds hundreds of tooltips, and an eager Radix tooltip is ~13 fibers with effects per
 * trigger. Until the first pointer move or focus (the events Radix opens on), or `open`/`defaultOpen`, the trigger is a
 * plain Slot and the content renders nothing. Then TooltipContent mounts the Radix root with a Radix trigger that renders
 * no DOM of its own: it anchors on the real trigger element and hands its handlers and attributes to it, so the trigger
 * element is never remounted and keeps its focus, state and DOM.
 */
function Tooltip({
  children,
  ...rootProps
}: React.ComponentProps<typeof TooltipPrimitive.Root>) {
  const [activated, setActivated] = React.useState(false)
  const [radixTrigger, setRadixTrigger] = React.useState<LazyTooltip["radixTrigger"]>({ state: "closed" })
  const trigger = React.useRef<HTMLElement | null>(null)
  const radixRef = React.useRef<React.Ref<HTMLElement> | undefined>(undefined)
  const radixHandlers = React.useRef<RadixTriggerHandlers | null>(null)
  const pending = React.useRef<Replay[]>([])
  // Once mounted, Radix stays mounted: the trigger forwards to its handlers from then on.
  if (!activated && (rootProps.open === true || rootProps.defaultOpen === true)) {
    setActivated(true)
  }
  const tooltip: LazyTooltip = {
    rootProps,
    mounted: activated,
    trigger,
    radixRef,
    radixHandlers,
    pending,
    activate: (replay) => {
      pending.current.push(replay)
      setActivated(true)
    },
    radixTrigger,
    setRadixTrigger,
  }
  return <LazyTooltipContext value={tooltip}>{children}</LazyTooltipContext>
}

function TooltipTrigger({
  asChild,
  ref,
  onPointerMove,
  onPointerLeave,
  onPointerDown,
  onFocus,
  onBlur,
  onClick,
  "aria-describedby": describedBy,
  ...props
}: React.ComponentProps<typeof TooltipPrimitive.Trigger>) {
  const tooltip = useLazyTooltip("TooltipTrigger")
  const { trigger, radixRef } = tooltip
  const triggerRef = React.useCallback(
    (node: HTMLButtonElement | null) => {
      trigger.current = node
      assignRef(ref, node)
      assignRef(radixRef.current, node)
    },
    [ref, trigger, radixRef]
  )
  const radix = () => tooltip.radixHandlers.current
  const Comp = asChild ? Slot.Root : "button"
  return (
    <Comp
      data-state={tooltip.radixTrigger.state}
      data-slot="tooltip-trigger"
      {...props}
      aria-describedby={[describedBy, tooltip.radixTrigger.describedBy].filter(Boolean).join(" ") || undefined}
      ref={triggerRef}
      onPointerMove={(event) => {
        onPointerMove?.(event)
        const handlers = radix()
        if (handlers) {
          handlers.onPointerMove?.(event)
        } else if (event.pointerType !== "touch" && !event.defaultPrevented) {
          // Synchronously, so the open delay starts at this move as with an eager tooltip. Radix ignores touch moves and
          // prevented events, so those mount nothing.
          flushSync(() => tooltip.activate((handlers) => handlers.onPointerMove?.(event)))
        }
      }}
      onPointerDown={(event) => {
        onPointerDown?.(event)
        const handlers = radix()
        if (handlers) {
          handlers.onPointerDown?.(event)
        } else if (!event.defaultPrevented) {
          // Replayed before the focus that follows the press, so Radix keeps that focus from opening the tooltip.
          tooltip.activate((handlers) => handlers.onPointerDown?.(event))
        }
      }}
      onFocus={(event) => {
        onFocus?.(event)
        const handlers = radix()
        if (handlers) {
          handlers.onFocus?.(event)
        } else if (!event.defaultPrevented) {
          // Not flushed: focus can arrive from a .focus() call inside a React effect, where flushSync is not allowed.
          tooltip.activate((handlers) => handlers.onFocus?.(event))
        }
      }}
      onPointerLeave={(event) => {
        onPointerLeave?.(event)
        radix()?.onPointerLeave?.(event)
      }}
      onBlur={(event) => {
        onBlur?.(event)
        // A focus that left before Radix mounted opens nothing.
        tooltip.pending.current = []
        radix()?.onBlur?.(event)
      }}
      onClick={(event) => {
        onClick?.(event)
        radix()?.onClick?.(event)
      }}
    />
  )
}

/** Rendered by the Radix trigger in place of an element: anchors Radix on the real trigger and bridges to it. */
function RadixTriggerBridge({
  ref,
  "data-state": state,
  "aria-describedby": describedBy,
  ...handlers
}: RadixTriggerHandlers & {
  ref?: React.Ref<HTMLElement>
  "data-state"?: string
  "aria-describedby"?: string
}) {
  const tooltip = useLazyTooltip("TooltipContent")
  const { trigger, radixRef, radixHandlers, pending, setRadixTrigger } = tooltip
  React.useLayoutEffect(() => {
    radixRef.current = ref
    assignRef(ref, trigger.current)
    return () => {
      radixRef.current = undefined
      assignRef(ref, null)
    }
  }, [ref, radixRef, trigger])
  React.useLayoutEffect(() => {
    radixHandlers.current = handlers
    const replays = pending.current
    pending.current = []
    replays.forEach((replay) => replay(handlers))
  })
  React.useLayoutEffect(() => () => {
    radixHandlers.current = null
  }, [radixHandlers])
  React.useLayoutEffect(() => {
    setRadixTrigger({ state: state ?? "closed", describedBy })
  }, [state, describedBy, setRadixTrigger])
  return null
}

export type TooltipDetailsProps = {
  subject: React.ReactNode
  facts?: readonly React.ReactNode[]
  status?: { state: SiteState; label: string }
  hint?: string
}

const tooltipStatusClass: Partial<Record<SiteState, string>> = {
  ok: "text-status-ok",
  warning: "text-status-warn",
  down: "text-status-down",
  failed: "text-status-down",
  "check-error": "text-status-error",
  maintenance: "text-status-info",
}

const tooltipPanelClass =
  "tooltip-panel z-50 w-fit max-w-[min(28rem,var(--radix-tooltip-content-available-width,calc(100vw-1rem)))] rounded-[6px] border border-tooltip-border bg-tooltip-surface px-[9px] py-1.5 font-mono text-xs leading-[17px] text-tooltip-subject shadow-overlay wrap-anywhere"

function TooltipDetails({ subject, facts, status, hint }: TooltipDetailsProps) {
  return (
    <div data-slot="tooltip-details" className="text-tooltip-muted">
      <p className="text-tooltip-subject">{subject}</p>
      {facts?.map((fact, index) => (
        <div key={index}>{fact}</div>
      ))}
      {status && (
        <p
          data-tooltip-status={status.state}
          className={tooltipStatusClass[status.state]}
        >
          {status.label}
        </p>
      )}
      {hint && <p>{hint}</p>}
    </div>
  )
}

function TooltipPanel({ className, ...props }: React.ComponentProps<"div">) {
  return (
    <div
      data-slot="tooltip-content"
      role="tooltip"
      className={cn(
        tooltipPanelClass,
        "origin-(--radix-tooltip-content-transform-origin) motion-safe:animate-[motion-pop-in_var(--motion-enter)_var(--ease-out)] data-[state=closed]:animate-none data-[state=instant-open]:animate-none",
        className
      )}
      {...props}
    />
  )
}

function TooltipContent({
  className,
  sideOffset = 8,
  collisionPadding = 8,
  children,
  ...props
}: React.ComponentProps<typeof TooltipPrimitive.Content>) {
  const tooltip = useLazyTooltip("TooltipContent")
  if (!tooltip.mounted) {
    return null
  }
  return (
    <TooltipPrimitive.Root data-slot="tooltip" {...tooltip.rootProps}>
      <TooltipPrimitive.Trigger asChild>
        <RadixTriggerBridge />
      </TooltipPrimitive.Trigger>
      <TooltipPrimitive.Portal>
        <TooltipPrimitive.Content
          asChild
          sideOffset={sideOffset}
          collisionPadding={collisionPadding}
          {...props}
        >
          <TooltipPanel className={className}>{children}</TooltipPanel>
        </TooltipPrimitive.Content>
      </TooltipPrimitive.Portal>
    </TooltipPrimitive.Root>
  )
}

export {
  Tooltip,
  TooltipTrigger,
  TooltipContent,
  TooltipDetails,
  TooltipPanel,
  TooltipProvider,
  tooltipPanelClass,
}
