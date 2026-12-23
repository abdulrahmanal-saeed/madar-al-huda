package com.abdulrahmanalsaeed.madaralhuda

import android.app.Activity
import android.content.Context
import android.graphics.Color
import android.graphics.drawable.GradientDrawable
import android.hardware.Sensor
import android.hardware.SensorEvent
import android.hardware.SensorEventListener
import android.hardware.SensorManager
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.text.Editable
import android.text.InputType
import android.text.TextWatcher
import android.view.Gravity
import android.view.View
import android.view.ViewGroup.LayoutParams.MATCH_PARENT
import android.view.ViewGroup.LayoutParams.WRAP_CONTENT
import android.view.WindowInsets
import android.view.WindowManager
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import java.text.DateFormat
import java.util.Date
import java.util.Locale
import kotlin.math.sqrt
import kotlin.random.Random

/**
 * The ringing alarm over the lock screen. Whatever the chosen task, a plain
 * stop button appears after a minute, so nobody is ever left with an alarm
 * they cannot stop.
 */
class FajrAlarmActivity : Activity(), SensorEventListener {
    private val handler = Handler(Looper.getMainLooper())
    private var sensors: SensorManager? = null
    private var shakes = 0
    private var lastShakeAt = 0L
    private var progress: TextView? = null
    private lateinit var clock: TextView
    private lateinit var stopAnyway: Button

    companion object {
        private var open: FajrAlarmActivity? = null
        private const val SHAKES = 20
        private const val SHAKE_FORCE = 16f
        private const val STOP_ANYWAY_MS = 60_000L

        fun finishOpen() {
            open?.finish()
        }
    }

    private fun text(key: String) = FajrAlarm.text(this, key)
    private fun dp(value: Int) = (value * resources.displayMetrics.density).toInt()

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (!FajrAlarmService.ringing && FajrAlarm.refused(this) == null) {
            finish()
            return
        }
        open = this
        if (Build.VERSION.SDK_INT >= 27) {
            setShowWhenLocked(true)
            setTurnScreenOn(true)
        } else {
            @Suppress("DEPRECATION")
            window.addFlags(WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or
                WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON)
        }
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        startSound(accepted = false, tries = 0)
    }

    /**
     * Without exact-alarm access Android refuses the sound service in the
     * background, but accepts it from a screen the user can see: this one.
     */
    private fun startSound(accepted: Boolean, tries: Int) {
        when {
            FajrAlarmService.ringing -> {
                // Android may ignore the change until a screen is showing.
                FajrAlarm.raiseVolume(this)
                build()
            }
            // Stopped from the notice, or refused again: the notice keeps ringing.
            tries >= 25 || (!accepted && FajrAlarm.refused(this) == null) -> finish()
            else -> {
                val started = accepted || FajrAlarm.startRefused(this)
                handler.postDelayed({ startSound(started, tries + 1) }, 200)
            }
        }
    }

    private fun build() {
        val plan = FajrAlarm.ringing(this)
        val arabic = plan?.optString("lang") == "ar"
        val column = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            layoutDirection = if (arabic) View.LAYOUT_DIRECTION_RTL else View.LAYOUT_DIRECTION_LTR
            setPadding(dp(24), dp(48), dp(24), dp(32))
        }
        clock = label("", 64f).apply { typeface = android.graphics.Typeface.create("sans-serif-light", 0) }
        column.addView(clock)
        column.addView(label(text("title"), 24f))
        column.addView(label(text("body"), 16f).apply { alpha = .85f })

        val area = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(0, dp(32), 0, dp(16))
        }
        when (plan?.optString("task")) {
            "maths" -> maths(area)
            "shake" -> if (!shake(area)) maths(area)
            "phrase" -> phrase(area, plan.optString("phrase"))
            else -> area.addView(button(text("stop"), filled = true) { stop() })
        }
        column.addView(area, LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT))

        if (FajrAlarmService.snoozesLeft > 0) {
            column.addView(button(text("snooze"), filled = false) { FajrAlarm.snooze(this) })
        }
        stopAnyway = button(text("stopAnyway"), filled = false) { stop() }.apply { visibility = View.GONE }
        column.addView(stopAnyway)

        val scroll = ScrollView(this).apply {
            isFillViewport = true
            background = GradientDrawable(GradientDrawable.Orientation.TOP_BOTTOM,
                intArrayOf(Color.rgb(8, 27, 43), Color.rgb(15, 76, 71)))
            addView(column, LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT))
        }
        scroll.setOnApplyWindowInsetsListener { view, insets ->
            if (Build.VERSION.SDK_INT >= 30) {
                val bars = insets.getInsets(WindowInsets.Type.systemBars() or
                    WindowInsets.Type.displayCutout() or WindowInsets.Type.ime())
                view.setPadding(bars.left, bars.top, bars.right, bars.bottom)
            } else {
                @Suppress("DEPRECATION")
                view.setPadding(insets.systemWindowInsetLeft, insets.systemWindowInsetTop,
                    insets.systemWindowInsetRight, insets.systemWindowInsetBottom)
            }
            insets
        }
        setContentView(scroll)
        handler.post(object : Runnable {
            override fun run() {
                val locale = Locale.forLanguageTag(if (arabic) "ar" else "en")
                clock.text = DateFormat.getTimeInstance(DateFormat.SHORT, locale).format(Date())
                if (SystemClock.elapsedRealtime() - FajrAlarmService.since >= STOP_ANYWAY_MS &&
                    plan?.optString("task", "none") != "none") {
                    stopAnyway.visibility = View.VISIBLE
                }
                handler.postDelayed(this, 1000)
            }
        })
    }

    private fun label(value: String, size: Float) = TextView(this).apply {
        text = value
        textSize = size
        setTextColor(Color.WHITE)
        gravity = Gravity.CENTER
        setPadding(0, dp(4), 0, dp(4))
    }

    private fun button(value: String, filled: Boolean, onTap: () -> Unit) = Button(this).apply {
        text = value
        textSize = 18f
        isAllCaps = false
        minHeight = dp(56)
        setTextColor(if (filled) Color.rgb(8, 27, 43) else Color.WHITE)
        background = GradientDrawable().apply {
            cornerRadius = dp(28).toFloat()
            if (filled) setColor(Color.rgb(233, 196, 106)) else setStroke(dp(1), Color.argb(150, 255, 255, 255))
        }
        layoutParams = LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT).apply { topMargin = dp(12) }
        setOnClickListener { onTap() }
    }

    private fun stop() {
        FajrAlarm.stop(this)
        finish()
    }

    /** A sum answered on the screen's own keys, so no keyboard is needed. */
    private fun maths(area: LinearLayout) {
        val a = Random.nextInt(12, 60)
        val b = Random.nextInt(12, 40)
        // Left to right in both languages, as sums are written.
        area.addView(label("\u2066$a + $b = ?\u2069", 34f))
        val answer = label(" ", 34f)
        area.addView(answer)
        var typed = ""
        fun show() {
            answer.text = typed.ifEmpty { " " }
            answer.setTextColor(Color.WHITE)
        }
        val rows = listOf(listOf("1", "2", "3"), listOf("4", "5", "6"), listOf("7", "8", "9"), listOf("⌫", "0", "✓"))
        for (row in rows) {
            val line = LinearLayout(this).apply { layoutDirection = View.LAYOUT_DIRECTION_LTR }
            for (key in row) {
                line.addView(button(key, filled = key == "✓") {
                    when (key) {
                        "⌫" -> { typed = typed.dropLast(1); show() }
                        "✓" -> if (typed.toIntOrNull() == a + b) stop() else {
                            typed = ""
                            answer.text = text("tryAgain")
                            answer.setTextColor(Color.rgb(255, 180, 170))
                        }
                        else -> { typed = (typed + key).take(4); show() }
                    }
                }.apply {
                    contentDescription = when (key) {
                        "⌫" -> text("delete")
                        "✓" -> text("confirm")
                        else -> key
                    }
                    layoutParams = LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f).apply {
                        setMargins(dp(4), dp(4), dp(4), dp(4))
                    }
                })
            }
            area.addView(line, LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT))
        }
    }

    /** False when the phone has no motion sensor. */
    private fun shake(area: LinearLayout): Boolean {
        val manager = getSystemService(Context.SENSOR_SERVICE) as? SensorManager ?: return false
        val sensor = manager.getDefaultSensor(Sensor.TYPE_ACCELEROMETER) ?: return false
        sensors = manager
        area.addView(label(text("shake"), 20f))
        progress = label("$SHAKES", 48f).also(area::addView)
        return manager.registerListener(this, sensor, SensorManager.SENSOR_DELAY_GAME)
    }

    override fun onSensorChanged(event: SensorEvent) {
        val (x, y, z) = event.values
        val now = SystemClock.elapsedRealtime()
        if (sqrt(x * x + y * y + z * z) < SHAKE_FORCE || now - lastShakeAt < 220) return
        lastShakeAt = now
        shakes++
        progress?.text = "${(SHAKES - shakes).coerceAtLeast(0)}"
        if (shakes >= SHAKES) stop()
    }

    override fun onAccuracyChanged(sensor: Sensor?, accuracy: Int) = Unit

    private fun phrase(area: LinearLayout, phrase: String) {
        if (phrase.isBlank()) {
            area.addView(button(text("stop"), filled = true) { stop() })
            return
        }
        area.addView(label(text("write"), 16f))
        area.addView(label(phrase, 28f))
        area.addView(EditText(this).apply {
            textSize = 22f
            gravity = Gravity.CENTER
            setTextColor(Color.WHITE)
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS
            contentDescription = text("write")
            addTextChangedListener(object : TextWatcher {
                override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) = Unit
                override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) = Unit
                override fun afterTextChanged(s: Editable?) {
                    if (plain(s.toString()) == plain(phrase)) stop()
                }
            })
        }, LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT))
    }

    /** Letters only: vowel marks, hamza seats, case and spaces do not matter. */
    private fun plain(value: String) = value.lowercase(Locale.ROOT)
        .replace(Regex("[أإآٱ]"), "ا").replace('ى', 'ي').replace('ة', 'ه')
        .filter { it.isLetter() }

    @Deprecated("Back never silences the alarm")
    override fun onBackPressed() = Unit

    override fun onDestroy() {
        if (open === this) open = null
        sensors?.unregisterListener(this)
        handler.removeCallbacksAndMessages(null)
        super.onDestroy()
    }
}
