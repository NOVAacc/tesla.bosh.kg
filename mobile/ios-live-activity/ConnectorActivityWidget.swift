import ActivityKit
import SwiftUI
import WidgetKit

@main
struct ConnectorActivityWidget: Widget {
    var body: some WidgetConfiguration {
        ActivityConfiguration(for: ConnectorActivityAttributes.self) { context in
            details(context)
                .padding(16)
                .widgetURL(context.attributes.destination)
        } dynamicIsland: { context in
            DynamicIsland {
                DynamicIslandExpandedRegion(.bottom) {
                    details(context)
                        .padding(.horizontal, 8)
                }
            } compactLeading: {
                bolt
            } compactTrailing: {
                timer(context)
                    .frame(width: 46)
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
                Text(timerInterval: context.state.start...context.state.end, countsDown: true, showsHours: false)
            }
        }
        .monospacedDigit()
        .lineLimit(1)
    }

    private func details(_ context: ActivityViewContext<ConnectorActivityAttributes>) -> some View {
        HStack(spacing: 14) {
            VStack(alignment: .leading, spacing: 4) {
                Label { Text("Bosh Charge") } icon: { bolt }
                    .font(.caption.weight(.semibold))
                Text(context.state.outcome == "free" ? "Разъём свободен" :
                     (context.isStale || context.state.outcome == "expired" ? "Ожидание завершено" : "Ждём свободный разъём"))
                    .font(.headline)
                Text(context.attributes.station + " · " + context.attributes.connector)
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
