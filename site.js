/*
 * 모든 페이지가 함께 쓰는 동작.
 *   - 헤더 배경 전환, 모바일 메뉴
 *   - 히어로 카드 기울임 (.hero-card)
 *   - 숫자 카운트업 (.count[data-count-to])
 *   - 이용 방법 단계 점등 (.steps)
 *   - 홈의 축하 메시지 미리보기 (#recent-messages). 서버가 없으면 관련 요소를 계속 숨겨 둔다.
 * 스크립트가 꺼져 있어도 글과 숫자는 모두 HTML에 들어 있다. 여기서는 그 위에 효과만 얹는다.
 */
(() => {
  'use strict';

  document.documentElement.classList.add('js');
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ---------------------------------------------------------- 헤더와 메뉴 */
  const header = document.querySelector('.site-header');
  const toggle = document.querySelector('.nav-toggle');
  const menu = document.getElementById('menu');

  if (header) {
    const onScroll = () => header.classList.toggle('is-scrolled', window.scrollY > 12);
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
  }

  if (header && toggle && menu) {
    const setOpen = (open) => {
      header.classList.toggle('is-open', open);
      toggle.setAttribute('aria-expanded', String(open));
      toggle.textContent = open ? '메뉴 닫기' : '메뉴';
    };

    toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
    // 메뉴 안의 링크를 누르거나, 바깥을 누르거나, Esc를 누르면 닫는다.
    menu.addEventListener('click', (event) => {
      if (event.target.closest('a')) setOpen(false);
    });
    document.addEventListener('click', (event) => {
      if (!header.contains(event.target)) setOpen(false);
    });
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
        setOpen(false);
        toggle.focus();
      }
    });
    // 화면이 넓어지면 열린 상태를 정리한다.
    window.matchMedia('(min-width: 861px)').addEventListener('change', (event) => {
      if (event.matches) setOpen(false);
    });
  }

  /* ---------------------------------------------------------- 히어로 카드 기울임 */
  const tiltArea = document.querySelector('.hero-visual');
  const tiltCard = document.querySelector('.hero-card');
  if (tiltArea && tiltCard && !reduceMotion) {
    const MAX_DEG = 9;
    const setTilt = (x, y) => {
      tiltCard.style.setProperty('--ry', (x * MAX_DEG * 2).toFixed(1) + 'deg');
      tiltCard.style.setProperty('--rx', (-y * MAX_DEG * 2).toFixed(1) + 'deg');
    };
    tiltArea.addEventListener('pointermove', (event) => {
      const r = tiltArea.getBoundingClientRect();
      setTilt((event.clientX - r.left) / r.width - 0.5, (event.clientY - r.top) / r.height - 0.5);
    });
    ['pointerleave', 'pointercancel', 'pointerup'].forEach((name) => tiltArea.addEventListener(name, () => setTilt(0, 0)));
  }

  /* ---------------------------------------------------------- 숫자 카운트업 */
  const counters = document.querySelectorAll('.count[data-count-to]');
  const formatNumber = (n) => n.toLocaleString('ko-KR');

  function runCount(el) {
    const target = Number(el.dataset.countTo);
    if (!Number.isFinite(target) || target <= 0) return;
    const duration = 1800;
    const start = performance.now();
    const tick = (now) => {
      const t = Math.min(1, (now - start) / duration);
      const eased = 1 - Math.pow(1 - t, 3);
      el.textContent = formatNumber(Math.round(target * eased));
      if (t < 1) requestAnimationFrame(tick);
      else el.textContent = formatNumber(target);   // 항상 정확히 목표 값에서 멈춘다
    };
    el.textContent = formatNumber(0);
    requestAnimationFrame(tick);
  }

  // 움직임 줄이기 설정이거나 IntersectionObserver가 없으면 HTML의 최종 값을 그대로 둔다.
  if (counters.length && !reduceMotion && 'IntersectionObserver' in window) {
    const countObserver = new IntersectionObserver((entries, observer) => {
      entries.forEach((entry) => {
        if (!entry.isIntersecting) return;
        observer.unobserve(entry.target);
        runCount(entry.target);
      });
    }, { threshold: 0.4 });
    counters.forEach((el) => countObserver.observe(el));
  }

  /* ---------------------------------------------------------- 단계 점등 */
  const steps = document.querySelector('.steps');
  if (steps && !reduceMotion && 'IntersectionObserver' in window) {
    steps.classList.add('steps-animate');   // 이 클래스가 있을 때만 아직 안 켜진 단계가 흐려진다
    const stepObserver = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-lit');
          stepObserver.unobserve(entry.target);
        }
      });
    }, { threshold: 0.6 });
    steps.querySelectorAll('li').forEach((li) => stepObserver.observe(li));
  }

  /* ---------------------------------------------------------- 축하 메시지 미리보기 (홈) */
  const list = document.getElementById('recent-messages');
  if (list) {
    const empty = document.getElementById('recent-empty');

    const reveal = () => document.querySelectorAll('[data-needs-api]').forEach((el) => { el.hidden = false; });

    // 이름과 내용은 textContent로만 넣는다 (innerHTML 사용 금지).
    const render = (items) => {
      list.replaceChildren();
      items.forEach((item) => {
        const li = document.createElement('li');
        const name = document.createElement('strong');
        name.textContent = item.name;
        const text = document.createElement('p');
        text.textContent = item.message;
        li.append(name, text);
        list.append(li);
      });
      if (empty) empty.hidden = items.length > 0;
    };

    fetch('api/guestbook.php?limit=3', { headers: { Accept: 'application/json' } })
      .then((res) => res.json())
      .then((data) => {
        // 정적 호스팅처럼 서버가 없으면 여기서 JSON 변환이 실패해 아무것도 보여주지 않는다.
        if (!data || data.ok !== true || !Array.isArray(data.items)) return;
        render(data.items);
        reveal();
      })
      .catch(() => { /* 서버가 없으면 축하 메시지 관련 요소는 숨겨진 채로 둔다 */ });
  }
})();
