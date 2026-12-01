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

type LazyTooltip = {
  rootProps: Omit<React.ComponentProps<typeof TooltipPrimitive.Root>, "children">
  mounted: boolean
  trigger: React.RefObject<HTMLElement | null>
  radixHandlers: React.RefObject<RadixTriggerHandlers | null>
  /** The event that mounted Radix, replayed into its handlers once they exist. */
  activation: React.RefObject<((handlers: RadixTriggerHandlers) => void) | null>
  activate: (replay: (handlers: RadixTriggerHandlers) => void) => void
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
  const radixHandlers = React.useRef<RadixTriggerHandlers | null>(null)
  const activation = React.useRef<LazyTooltip["activation"]["current"]>(null)
  // Once mounted, Radix stays mounted: the trigger forwards to its handlers from then on.
  if (!activated && (rootProps.open === true || rootProps.defaultOpen === true)) {
    setActivated(true)
  }
  const tooltip: LazyTooltip = {
    rootProps,
    mounted: activated,
    trigger,
    radixHandlers,
    activation,
    activate: (replay) => {
      activation.current = replay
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
  const { trigger } = tooltip
  const triggerRef = React.useCallback(
    (node: HTMLButtonElement | null) => {
      trigger.current = node
      assignRef(ref, node)
    },
    [ref, trigger]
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
        } else {
          // Synchronously, so the open delay starts at this move as with an eager tooltip. Focus is not flushed: it can
          // arrive from a .focus() call inside a React effect, where flushSync is not allowed.
          flushSync(() => tooltip.activate((handlers) => handlers.onPointerMove?.(event)))
        }
      }}
      onFocus={(event) => {
        onFocus?.(event)
        const handlers = radix()
        if (handlers) {
          handlers.onFocus?.(event)
        } else {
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
        tooltip.activation.current = null
        radix()?.onBlur?.(event)
      }}
      onPointerDown={(event) => {
        onPointerDown?.(event)
        radix()?.onPointerDown?.(event)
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
  const { trigger, setRadixTrigger } = tooltip
  React.useLayoutEffect(() => {
    assignRef(ref, trigger.current)
    return () => assignRef(ref, null)
  }, [ref, trigger])
  React.useLayoutEffect(() => {
    tooltip.radixHandlers.current = handlers
    const replay = tooltip.activation.current
    tooltip.activation.current = null
    replay?.(handlers)
  })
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
