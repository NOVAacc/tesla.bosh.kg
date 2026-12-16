import ActivityKit
import SwiftUI
import WidgetKit

@main
struct ConnectorActivityWidget: Widget {
    var body: some WidgetConfiguration {
        ActivityConfiguration(for: ConnectorActivityAttributes.self) { context in
            details(context)
                .padding(.horizontal, 12).padding(.vertical, 8)
                .widgetURL(context.attributes.destination)
        } dynamicIsland: { context in
            DynamicIsland {
                DynamicIslandExpandedRegion(.bottom) {
                    details(context)
                        .padding(.horizontal, 8)
                }
            } compactLeading: {
                HStack(spacing: 2) {
                    bolt
                    if rows(context).count > 1 { Text("\(rows(context).count)") }
                }
            } compactTrailing: {
                timer(context)
                    .frame(width: 60)
            } minimal: {
                bolt
            }
            .widgetURL(context.attributes.destination)
        }
    }

    private var bolt: some View {
        Image(systemName: "bolt.fill")
            .foregroundStyle(Color(red: 0.67, green: 1, blue: 0.24))
            .accessibilityLabel("Bosh Charge")
    }

    private func timer(_ context: ActivityViewContext<ConnectorActivityAttributes>) -> some View {
        Group {
            if context.state.outcome == "free" {
                Image(systemName: "checkmark")
                    .accessibilityLabel("Разъём свободен")
            } else if context.isStale || context.state.outcome == "expired" {
                Text("0:00")
            } else {
                Text(timerInterval: context.state.start...context.state.end, countsDown: true, showsHours: true)
            }
        }
        .monospacedDigit()
        .lineLimit(1)
    }

    private func rows(_ context: ActivityViewContext<ConnectorActivityAttributes>) -> [ConnectorActivityAttributes.Wait] {
        let ids = context.state.activeIDs
        return (context.attributes.waits ?? []).filter { ids?.contains($0.id) ?? true }
    }

    @ViewBuilder
    private func details(_ context: ActivityViewContext<ConnectorActivityAttributes>) -> some View {
        let items = rows(context)
        if (context.attributes.waits?.count ?? 0) > 1 && !items.isEmpty && !context.isStale && context.state.outcome == "waiting" {
            let dense = items.count > 5
            VStack(alignment: .leading, spacing: 3) {
                HStack {
                    bolt
                    Text("Bosh Charge").bold()
                    Spacer()
                    Text("Ожиданий: \(items.count)").foregroundStyle(.secondary)
                }.font(.system(size: 13))
                Grid(horizontalSpacing: 10, verticalSpacing: 2) {
                    ForEach(0..<(dense ? (items.count + 1) / 2 : items.count), id: \.self) { index in
                        GridRow {
                            row(items[index], start: context.state.start, dense: dense)
                            if dense && index + (items.count + 1) / 2 < items.count {
                                row(items[index + (items.count + 1) / 2], start: context.state.start, dense: true)
                            }
                        }
                    }
                }
            }
        } else {
            single(context)
        }
    }

    private func row(_ item: ConnectorActivityAttributes.Wait, start: Date, dense: Bool) -> some View {
        let end = Date(timeIntervalSince1970: item.expiresAt)
        return HStack(spacing: 4) {
            Text(dense ? item.station : item.station + " · " + item.connector)
                .truncationMode(.tail)
                .frame(maxWidth: .infinity, alignment: .leading)
            Text(timerInterval: min(start, end)...end, countsDown: true, showsHours: true)
                .monospacedDigit().multilineTextAlignment(.trailing)
                .frame(width: dense ? 56 : 74)
        }
        .font(.system(size: dense ? 12 : 15, weight: .medium))
        .lineLimit(1).minimumScaleFactor(0.8)
    }

    private func single(_ context: ActivityViewContext<ConnectorActivityAttributes>) -> some View {
        HStack(spacing: 14) {
            VStack(alignment: .leading, spacing: 4) {
                Label { Text("Bosh Charge") } icon: { bolt }
                    .font(.caption.weight(.semibold))
                Text(context.state.outcome == "free" ? "Разъём свободен" :
                     (context.isStale || context.state.outcome == "expired" ? "Ожидание завершено" : "Ждём свободный разъём"))
                    .font(.headline)
                Text((rows(context).first?.station ?? context.attributes.station) + " · " + (rows(context).first?.connector ?? context.attributes.connector))
                    .font(.subheadline)
                    .foregroundStyle(.secondary)
                    .lineLimit(1)
            }
            Spacer(minLength: 0)
            timer(context)
                .font(.title2.weight(.semibold))
                .frame(width: 76, alignment: .trailing)
        }
    }
}
